<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Snapshot\Export;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportDocument;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportInput;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportJson;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\ExportTarget;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(SnapshotExportCommand::class)]
#[CoversClass(ExportTarget::class)]
#[CoversClass(ExportInput::class)]
#[CoversClass(ExportDocument::class)]
#[CoversClass(ExportJson::class)]
final class SnapshotExportCommandTest extends TestCase
{
    private string $root;
    private string $cwd;

    protected function setUp(): void
    {
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $this->cwd = $cwd;
        $this->root = sys_get_temp_dir() . '/snapshot-export-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/project/src', 0o700, true);
        mkdir($this->root . '/cache', 0o700);
        chdir($this->root . '/project');
        file_put_contents('qmx.yaml', "paths: [src]\n");
        file_put_contents('src/Types.php', '<?php namespace App; class A { function f() { new B(); new B(); } } class B {} class Isolate {}');
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        $files = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function itDeliversOneCompleteDocumentToMergedStreamsAndProtectsRedirectedHistory(): void
    {
        file_put_contents('src/Types.php', '<?php namespace App; class A { function f() {' . str_repeat('new B();', 350) . '} } class B {}');
        $options = ['--format' => 'json', '--cache-dir' => $this->root . '/cache', '--no-progress' => true];
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        $output = new class ($stream) extends ConsoleOutput {
            /** @param resource $streamHandle */
            public function __construct(private $streamHandle)
            {
                parent::__construct();
                $this->setErrorOutput(new StreamOutput($this->streamHandle));
            }

            public function getStream()
            {
                return $this->streamHandle;
            }
        };
        try {
            self::assertSame(0, $this->command()->run(new ArrayInput($options + ['--workers' => '0']), $output));
            rewind($stream);
            $json = stream_get_contents($stream);
            self::assertIsString($json);
            self::assertGreaterThan(65536, \strlen($json));
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            self::assertCount(350, $data['edges']);
        } finally {
            fclose($stream);
        }
        $catalog = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($catalog);
        self::assertCount(1, $catalog);
        $bytes = file_get_contents($catalog[0]);
        $alias = fopen($catalog[0], 'ab');
        self::assertIsResource($alias);
        try {
            $fixed = new ArrayInput($options + ['id' => $data['id']]);
            self::assertSame(3, $this->command()->run($fixed, new StreamOutput($alias)));
        } finally {
            fclose($alias);
        }
        self::assertSame($bytes, file_get_contents($catalog[0]));
    }

    #[Test]
    public function itKeepsInvalidEmbeddedCacheRefusalsOutOfUnverifiedHistory(): void
    {
        $this->invoke(0, ['--format' => 'json', '--workers' => '0']);
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $before = hash_file('sha256', $files[0]);
        $check = (new ContainerFactory())->create()->get(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class);
        self::assertInstanceOf(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class, $check);
        foreach ([$this->command(), $check] as $command) {
            $stream = fopen($files[0], 'ab');
            self::assertIsResource($stream);
            try {
                $input = new ArrayInput(['--cache-dir' => true, '--format' => 'json']);
                self::assertSame(3, $command->run($input, new StreamOutput($stream)));
            } finally {
                fclose($stream);
            }
            self::assertSame($before, hash_file('sha256', $files[0]), $command->getName() ?? '');
        }
    }

    #[Test]
    public function itRejectsFalseAndArrayValuesInPlaceOfAbsentFixedOptions(): void
    {
        $data = json_decode($this->invoke(0, ['--format' => 'json', '--workers' => '0']), true, flags: \JSON_THROW_ON_ERROR);
        foreach (['--config' => false, '--workers' => [], '--direction' => false, '--namespace' => false] as $name => $value) {
            $this->invoke(3, ['id' => $data['id'], '--format' => 'json', $name => $value]);
        }
    }

    #[Test]
    public function itPreviewsButDoesNotLimitJsonOrDotAndReadsFixedIdsOffline(): void
    {
        $json = $this->invoke(0, ['--format' => 'json', '--workers' => '0', '--limit' => '1']);
        $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('timestamp', $data['meta']);
        self::assertSame('refreshed', $data['status']);
        self::assertTrue($data['complete']);
        self::assertCount(3, $data['nodes']);
        self::assertCount(2, $data['edges']);
        self::assertSame($data['edges'][0], $data['edges'][1]);
        self::assertSame('src/Types.php', $data['edges'][0]['sites'][0]['file']);
        unlink('qmx.yaml');
        unlink('src/Types.php');
        $options = ['id' => $data['id'], '--limit' => '1'];
        $preview = $this->invoke(0, $options);
        self::assertStringStartsWith($data['id'], $preview);
        self::assertStringContainsString('fixed snapshot', $preview);
        self::assertSame(1, substr_count($preview, 'Edge: '));
        self::assertStringContainsString('Truncated: more nodes', $preview);
        self::assertStringContainsString('Truncated: more edges', $preview);
        $this->invoke(0, $options + ['--format' => 'dot', '--direction' => 'TB', '--no-clusters' => true, '--output' => 'graph.dot']);
        $dot = file_get_contents('graph.dot');
        self::assertNotFalse($dot);
        self::assertStringContainsString('rankdir=TB;', $dot);
        self::assertStringContainsString('Isolate', $dot);
        self::assertStringNotContainsString('subgraph cluster_', $dot);
        self::assertSame(2, substr_count($dot, ' -> '));
        $this->invoke(3, $options + ['--format' => 'dot', '--namespace' => ['Absent']]);
    }

    #[Test]
    public function itRefusesContradictionsAndSourceAliasesBeforeRefresh(): void
    {
        link('src/Types.php', 'source-alias');
        foreach ([
            ['--direction' => 'LR'], ['--no-clusters' => true], ['--namespace' => ['App']],
            ['--exclude-namespace' => ['App']], ['--limit' => '0'], ['--output' => 'source-alias'],
            ['id' => 'fixed', '--verify' => true], ['id' => 'fixed', '--path' => ['src']],
        ] as $options) {
            $response = $this->invoke(3, ['--format' => 'json'] + $options);
            self::assertSame(3, json_decode($response, true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        }
        self::assertSame([], glob($this->root . '/cache/snapshots/*/*.qmx'));
        self::assertStringStartsWith('<?php', (string) file_get_contents('src/Types.php'));
    }

    #[Test]
    public function itProtectsHistoryAliasesAndReservedNamesBeforeOpeningAnOutput(): void
    {
        $data = json_decode($this->invoke(0, ['--format' => 'json', '--workers' => '0']), true, flags: \JSON_THROW_ON_ERROR);
        $catalog = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($catalog);
        self::assertCount(1, $catalog);
        $file = $catalog[0];
        $bytes = file_get_contents($file);
        link($file, 'alias');
        foreach ([$file, 'alias', \dirname($file) . '/new.json'] as $name) {
            $this->invoke(3, ['id' => $data['id'], '--output' => $name]);
        }
        self::assertSame($bytes, file_get_contents($file));
        self::assertSame($bytes, file_get_contents('alias'));
        self::assertFileDoesNotExist(\dirname($file) . '/new.json');
    }

    #[Test]
    public function itRefusesIncompleteAnalysisWithoutReplacingTheReport(): void
    {
        file_put_contents('src/Bad.php', '<?php class {');
        file_put_contents('old.json', 'retained');
        $json = $this->invoke(4, ['--format' => 'json', '--workers' => '0', '--output' => 'old.json']);
        self::assertSame(4, json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        self::assertSame('retained', file_get_contents('old.json'));
    }

    #[Test]
    public function itProtectsLiveInstallationInputsDuringCaptureAndReuse(): void
    {
        file_put_contents('composer.json', '{}');
        file_put_contents('composer.lock', '{"packages":[]}');
        link('composer.lock', 'alias');
        $options = ['--format' => 'json', '--workers' => '0'];
        $this->invoke(3, $options + ['--output' => 'composer.lock']);
        self::assertSame('{"packages":[]}', file_get_contents('composer.lock'));
        $saved = json_decode($this->invoke(0, $options), true, flags: \JSON_THROW_ON_ERROR);
        $this->invoke(3, $options + ['--no-refresh' => true, '--output' => 'alias']);
        self::assertSame('{"packages":[]}', file_get_contents('alias'));
        $fresh = json_decode($this->invoke(0, $options + ['--no-refresh' => true]), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('fresh', $fresh['status']);
        self::assertSame($saved['id'], $fresh['id']);
        unlink('composer.lock');
        unlink('composer.json');
        $this->invoke(0, ['id' => $saved['id'], '--output' => 'offline.json', '--format' => 'json']);
        self::assertFileExists('offline.json');
    }

    #[Test]
    public function itPreservesRefreshWarningsOutsideTheDotDocument(): void
    {
        $tester = new CommandTester($this->command());
        $status = $tester->execute([
            '--format' => 'dot', '--workers' => '0', '--cache-dir' => $this->root . '/cache',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(0, $status, $tester->getErrorOutput());
        self::assertStringContainsString('digraph Dependencies', $tester->getDisplay());
        self::assertStringNotContainsString('Warning:', $tester->getDisplay());
        self::assertStringContainsString('lacks reusable evidence', $tester->getErrorOutput());
    }

    #[Test]
    public function itPreservesRawBytesAcrossChunksAndChecksTheBudgetBeforeDelivery(): void
    {
        $payload = static fn(): array => ['rows' => (static function (): iterable {
            yield ['name' => str_repeat('x', 65536)];
            yield ['name' => "%FF\xff", 'literal' => '%FF'];
        })()];
        $chunks = iterator_to_array(ExportJson::checked($payload, 70000), false);
        self::assertGreaterThan(1, \count($chunks));
        $rows = json_decode(implode('', $chunks), true, flags: \JSON_THROW_ON_ERROR)['rows'];
        self::assertSame("%FF\xff", rawurldecode($rows[1]['name']['%']));
        self::assertSame('%FF', $rows[1]['literal']);
        $this->expectException(SnapshotFailure::class);
        ExportJson::checked($payload, 65536);
    }

    private function command(): SnapshotExportCommand
    {
        $container = (new ContainerFactory())->configure();
        $container->register(SnapshotExportCommand::class)->setAutowired(true)->setPublic(true);
        $container->compile();
        $command = $container->get(SnapshotExportCommand::class);
        self::assertInstanceOf(SnapshotExportCommand::class, $command);
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $manifest->beginInvocation();
        return $command;
    }

    /** @param array<string,mixed> $options */
    private function invoke(int $exit, array $options): string
    {
        $tester = new CommandTester($this->command());
        $code = $tester->execute($options + ['--cache-dir' => $this->root . '/cache', '--no-progress' => true], ['capture_stderr_separately' => true]);
        self::assertSame($exit, $code, $tester->getErrorOutput() . $tester->getDisplay());

        return $tester->getDisplay();
    }
}
