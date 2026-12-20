<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Git\Integration;

use Closure;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\Base\BlobBatch;
use Qualimetrix\Infrastructure\Git\Base\GitBaseSource;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;

#[CoversClass(GitBaseSource::class)]
final class GitBaseSourceTest extends TestCase
{
    private string $root;
    private GitBaseSource $source;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-base-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->source = new GitBaseSource(AbsolutePath::fromString($this->root));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    #[Test]
    public function itNeedsNoProcessForAnEmptyRequest(): void
    {
        $source = new GitBaseSource(AbsolutePath::fromString($this->root . '/absent'));
        $source->read([], static function (): void {
            self::fail('Unexpected delivery.');
        });
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function itReadsOriginalObjectsWithoutLookingUpPathsOrApplyingReplacements(): void
    {
        $this->git('init');
        $bytes = "a\0b\n";
        $original = $this->store($bytes);
        $empty = $this->store('');
        $this->git('replace', $original->key(), $empty->key());
        $versions = ["deleted/\nA.php" => $original, 'empty.php' => $empty, 'again.php' => $original];
        $seen = [];
        $this->source->read($versions, static function (string $path, string $payload) use (&$seen): void {
            $seen[] = [$path, $payload];
        });
        self::assertSame([["deleted/\nA.php", $bytes], ['empty.php', ''], ['again.php', $bytes]], $seen);
    }

    #[Test]
    public function itStreamsAGeneratedSourceExactlyAtThePayloadLimit(): void
    {
        $this->git('init');
        $version = $this->store(str_pad("<?php // @generated\n", 16_777_216));
        $this->source->read(['generated.php' => $version], static function (string $path, string $bytes): void {
            self::assertSame('generated.php', $path);
            self::assertSame(16_777_216, \strlen($bytes));
            self::assertStringStartsWith("<?php // @generated\n", $bytes);
        });
    }

    #[Test]
    public function itFailsTheWholeReadWhenALaterObjectIsMissingAndCanBeReused(): void
    {
        $this->git('init');
        $version = $this->store('original');
        $missing = new BlobVersion(str_repeat('1', \strlen($version->key())));
        $seen = new class {
            /** @var list<string> */
            public array $paths = [];
        };
        $accept = static function (string $path) use ($seen): void {
            $seen->paths[] = $path;
        };
        try {
            $this->source->read(['first.php' => $version, 'gone.php' => $missing], $accept);
            self::fail('Missing object accepted.');
        } catch (RuntimeException $error) {
            self::assertStringNotContainsString($missing->key(), $error->getMessage());
            self::assertSame(['first.php'], $seen->paths);
        }
        $this->source->read(['retry.php' => $version], $accept);
        self::assertSame(['first.php', 'retry.php'], $seen->paths);
    }

    #[Test]
    public function itStopsAStillRunningProducerAndPreservesTheConsumerException(): void
    {
        $process = $this->producer('sleep(10);');
        $failure = new RuntimeException('Consumer refused.');
        try {
            $this->exchange($process, static function () use ($failure): void {
                throw $failure;
            });
            self::fail('Consumer exception swallowed.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertTrue($process->isTerminated());
            self::assertTrue($process->isOutputDisabled());
        }
    }

    #[Test]
    public function itIgnoresStderrAndWaitsForSuccessfulExit(): void
    {
        $process = $this->producer('fwrite(STDERR, "ignored");');
        $this->exchange($process, static function (string $path, string $payload): void {
            self::assertSame(['a.php', ''], [$path, $payload]);
        });
        self::assertTrue($process->isSuccessful());
    }

    #[Test]
    public function itStopsAProducerOnMalformedOutputWithoutEchoingTheHeader(): void
    {
        $process = new Process([\PHP_BINARY, '-r', 'fgets(STDIN); echo "private header\n"; fflush(STDOUT); sleep(10);'], $this->root);
        try {
            $this->exchange($process, static function (): void {
                self::fail('Unexpected delivery.');
            });
            self::fail('Malformed response accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Invalid Git blob header.', $error->getMessage());
            self::assertTrue($process->isTerminated());
        }
    }

    #[Test]
    public function itRefusesACompleteResponseWithAnUnsuccessfulExitWithoutReportingStderr(): void
    {
        $process = $this->producer('fwrite(STDERR, "private diagnostic"); exit(7);');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/\AGit batch process failed\.\z/');
        $this->exchange($process, static function (): void {});
    }

    #[Test]
    public function itChargesTheLastConsumerToTheSameDeadlineEvenAfterProducerExit(): void
    {
        $process = $this->producer('exit(0);');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Git batch deadline exceeded.');
        $this->exchange($process, static function (): void {
            usleep(550_000);
        }, 0.5);
    }

    #[Test]
    public function itTimesOutAndReapsAProducerThatNeverExits(): void
    {
        $process = $this->producer('sleep(10);');
        try {
            $this->exchange($process, static function (): void {}, 0.2);
            self::fail('Producer outlived its budget.');
        } catch (RuntimeException) {
            self::assertTrue($process->isTerminated());
        }
    }

    private function producer(string $after): Process
    {
        return new Process([\PHP_BINARY, '-r', 'echo trim(fgets(STDIN)), " blob 0\n\n"; fflush(STDOUT); ' . $after], $this->root);
    }

    /** @param Closure(string, string): void $accept */
    private function exchange(Process $process, Closure $accept, float $seconds = 3.0): void
    {
        $batch = new BlobBatch(['a.php' => new BlobVersion(sha1("blob 0\0"))]);
        (new ReflectionMethod(GitBaseSource::class, 'run'))->invoke($this->source, $process, $batch, $accept, $seconds);
    }

    private function store(string $bytes): BlobVersion
    {
        file_put_contents($this->root . '/input', $bytes);

        return new BlobVersion($this->git('hash-object', '-w', '--no-filters', 'input'));
    }

    private function git(string ...$arguments): string
    {
        return trim((new Process(['git', ...$arguments], $this->root))->mustRun()->getOutput());
    }

    private function remove(string $directory): void
    {
        foreach (new FilesystemIterator($directory) as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            if ($entry->isDir() && !$entry->isLink()) {
                $this->remove($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
