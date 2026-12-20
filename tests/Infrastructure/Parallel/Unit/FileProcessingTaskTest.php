<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Unit;

use Amp\NullCancellation;
use Amp\Sync\Channel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\CyclomaticComplexityCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerBootstrap;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerComposition;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTask;

#[CoversClass(FileProcessingTask::class)]
final class FileProcessingTaskTest extends TestCase
{
    private string $directory;

    private string $previousLimit;

    protected function setUp(): void
    {
        WorkerBootstrap::reset();
        $this->previousLimit = (string) \ini_get('memory_limit');
        $this->directory = sys_get_temp_dir() . '/qmx-task-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/Subject.php', "<?php\nfinal class Subject { public function a(): int { return 1; } }\n");
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->previousLimit);
        WorkerBootstrap::reset();
        @unlink($this->directory . '/Subject.php');
        @unlink($this->directory . '/Other.php');
        @rmdir($this->directory);
    }

    /**
     * A worker is a separate process, so a limit the coordinator set does not
     * reach it on its own; the task is what carries it across.
     */
    #[Test]
    public function itRunsUnderTheMemoryLimitItCarries(): void
    {
        ini_set('memory_limit', '256M');

        $this->task('300M')->run(self::createStub(Channel::class), new NullCancellation());

        self::assertSame('300M', \ini_get('memory_limit'));
    }

    #[Test]
    public function itChecksOnlyTheCurrentTaskVersionOnAReusedProcessor(): void
    {
        $settings = $this->settings();
        $processor = WorkerBootstrap::getFileProcessor($settings);
        $first = AbsolutePath::fromString($this->directory . '/Subject.php');
        $second = AbsolutePath::fromString($this->directory . '/Other.php');
        $bytes = file_get_contents($first->value());
        self::assertIsString($bytes);
        $other = "<?php\rfinal class Other {}\r";
        file_put_contents($second->value(), $other);
        $a = new BlobVersion(sha1('blob ' . \strlen($bytes) . "\0" . $bytes));
        $b = new BlobVersion(sha1('blob ' . \strlen($other) . "\0" . $other));
        foreach ([
            [$first, $a, $a, true],
            [$second, $b, $b, false],
            [$first, $b, null, null],
            [$second, null, null, null],
            [$first, $a, $a, true],
        ] as [$path, $version, $expected, $compatible]) {
            $task = new FileProcessingTask($path, $settings, $this->previousLimit, $version);
            $result = $task->run(self::createStub(Channel::class), new NullCancellation());
            self::assertTrue($result->isSuccessful());
            self::assertSame($expected?->key(), $result->matchedVersion?->key);
            self::assertSame($compatible, $result->matchedVersion?->lineCompatible);
            self::assertSame($processor, WorkerBootstrap::getFileProcessor($settings));
        }
    }

    private function settings(): WorkerSettings
    {
        return new WorkerSettings(
            projectRoot: AbsolutePath::fromString($this->directory),
            documentForms: new RuleOptionDocumentForms(),
            composition: new WorkerComposition([CyclomaticComplexityCollector::class], DependencyVisitor::class),
        );
    }

    private function task(string $memoryLimit): FileProcessingTask
    {
        return new FileProcessingTask(AbsolutePath::fromString($this->directory . '/Subject.php'), $this->settings(), $memoryLimit);
    }
}
