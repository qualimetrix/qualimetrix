<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Baseline\Capture\BaselineGenerator;
use Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubBaselineRun;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(BaselineGenerateCommand::class)]
final class BaselineGenerateCommandTest extends TestCase
{
    private string $tempDir;
    private string $baselinePath;

    protected function setUp(): void
    {
        $this->tempDir = TempDirectory::create('qmx-baseline-generate-');
        $this->baselinePath = $this->tempDir . '/baseline.json';
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->tempDir);
    }

    #[Test]
    public function itWritesAnEmptyBaselineForACompleteNamedExclusion(): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/src/Legacy.php', '<?php namespace Sample; final class Legacy {}');
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Sample\\\\":"src/"}}}');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\ncache: {enabled: false}\n");
        $previous = getcwd();
        self::assertNotFalse($previous);
        try {
            chdir($this->tempDir);
            $command = (new ContainerFactory())->create()->get(BaselineGenerateCommand::class);
            self::assertInstanceOf(BaselineGenerateCommand::class, $command);
            $tester = new CommandTester($command);
            $tester->execute(['baseline' => $this->baselinePath, '--workers' => '0'], ['capture_stderr_separately' => true]);
        } finally {
            chdir($previous);
        }

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([], self::entriesOf($this->baselinePath));
        self::assertStringContainsString('1 named path(s) left out by exclude patterns', $tester->getErrorOutput());
    }

    #[Test]
    public function itDoesNotWriteABaselineWhenAnotherNamedPathFails(): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/src/Legacy.php', '<?php namespace Sample; final class Legacy {}');
        file_put_contents($this->tempDir . '/src/Broken.php', '<?php final class Broken {');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{exact: src/Legacy.php}]\ncache: {enabled: false}\n");
        $previous = getcwd();
        self::assertNotFalse($previous);
        try {
            chdir($this->tempDir);
            $command = (new ContainerFactory())->create()->get(BaselineGenerateCommand::class);
            self::assertInstanceOf(BaselineGenerateCommand::class, $command);
            $tester = new CommandTester($command);
            $tester->execute(['baseline' => $this->baselinePath, '--workers' => '0'], ['capture_stderr_separately' => true]);
        } finally {
            chdir($previous);
        }

        self::assertSame(4, $tester->getStatusCode());
        self::assertFileDoesNotExist($this->baselinePath);
        self::assertStringContainsString('Analysis incomplete', $tester->getDisplay());
    }

    /**
     * Regenerating over an existing file discards every acceptance it
     * records, including entries a user deliberately tightened — and the
     * command line that does it is the one that created the file.
     */
    #[Test]
    public function itPreparesAPrivateSiblingBeforeMeasuringForANewBaseline(): void
    {
        $observed = null;
        $duringAnalysis = function () use (&$observed): void {
            $observed = array_values(array_diff((array) scandir($this->tempDir), ['.', '..']));
        };

        $tester = $this->execute([], duringAnalysis: $duringAnalysis);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertIsArray($observed);
        self::assertCount(1, $observed, 'A staged baseline sibling must exist during analysis.');
        self::assertNotSame('baseline.json', $observed[0]);
        self::assertFileExists($this->baselinePath);
        self::assertSame(['baseline.json', 'baseline.json.lock'], array_values(array_diff((array) scandir($this->tempDir), ['.', '..'])));
    }

    /** @return iterable<string, array{int}> */
    public static function interruptionSignals(): iterable
    {
        yield 'SIGTERM' => [\SIGTERM];
        yield 'SIGINT' => [\SIGINT];
    }

    #[Test]
    #[DataProvider('interruptionSignals')]
    public function itKeepsAnExistingBaselineAndDiscardsItsSiblingOnSignal(int $signal): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('Signal handling is unavailable.');
        }
        file_put_contents($this->baselinePath, 'OLD');
        $ready = $this->tempDir . '/ready';
        $script = <<<'PHP'
require $argv[1];
$error = new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream();
$command = new \Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand(
    new \Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubBaselineRun(
        [],
        ['src'],
        \Qualimetrix\Core\Path\AbsolutePath::fromString($argv[2]),
        onMeasure: static function () use ($argv): void {
            file_put_contents($argv[4], 'READY');
            sleep(10);
        },
    ),
    new \Qualimetrix\Analysis\Policy\Baseline\Capture\BaselineGenerator(
        \Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry::withDefaults(),
        new \Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock(),
    ),
    new \Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter(),
    $error,
);
$command->setRefusalPresenter(new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter($error));
$tester = new \Symfony\Component\Console\Tester\CommandTester($command);
$tester->execute(['baseline' => $argv[3], 'paths' => ['src'], '--force' => true]);
exit($tester->getStatusCode());
PHP;
        $process = proc_open([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->tempDir, $this->baselinePath, $ready], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            self::assertFileExists($ready);
            $entries = scandir($this->tempDir);
            self::assertIsArray($entries);
            self::assertCount(1, array_filter($entries, static fn(string $name): bool => str_starts_with($name, '.qmx-')));
            self::assertTrue(proc_terminate($process, $signal));
            $deadline = microtime(true) + 5;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);
            self::assertFalse($status['running'], 'The interrupted baseline did not stop promptly.');
            self::assertSame('OLD', file_get_contents($this->baselinePath));
            $entries = scandir($this->tempDir);
            self::assertIsArray($entries);
            self::assertSame([], array_filter($entries, static fn(string $name): bool => str_starts_with($name, '.qmx-')));
            self::assertSame(128 + $signal, $status['exitcode']);
        } finally {
            if (\is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_file($ready)) {
                unlink($ready);
            }
        }
    }

    #[Test]
    public function itRefusesToOverwriteAnExistingBaselineWithoutForce(): void
    {
        file_put_contents($this->baselinePath, 'do not touch');

        $tester = $this->execute([]);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('already exists', $tester->getErrorOutput());
        self::assertSame('do not touch', file_get_contents($this->baselinePath));
    }

    #[Test]
    public function itOverwritesAnExistingBaselineUnderForce(): void
    {
        file_put_contents($this->baselinePath, 'do not touch');

        $tester = $this->execute(['--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([1], self::countsOf(self::entriesOf($this->baselinePath)));
    }

    #[Test]
    public function itPreservesTheDestinationModeUnderForce(): void
    {
        file_put_contents($this->baselinePath, 'do not touch');
        chmod($this->baselinePath, 0o600);

        $tester = $this->execute(['--force' => true]);

        clearstatcache(true, $this->baselinePath);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(0o600, fileperms($this->baselinePath) & 0o7777);
    }

    #[Test]
    public function itRefusesAMissingDestinationParentBeforeAnalysis(): void
    {
        $this->baselinePath = $this->tempDir . '/missing/baseline.json';
        $measured = false;

        $tester = $this->execute([], null, static function () use (&$measured): void {
            $measured = true;
        });

        self::assertSame(3, $tester->getStatusCode());
        self::assertFalse($measured);
        self::assertDirectoryDoesNotExist($this->tempDir . '/missing');
        self::assertStringContainsString('parent directory is missing', $tester->getErrorOutput());
    }

    #[Test]
    public function itRefusesToForceOverAReadOnlyFileBeforeAnalysis(): void
    {
        file_put_contents($this->baselinePath, 'do not touch');
        chmod($this->baselinePath, 0o444);
        clearstatcache(true, $this->baselinePath);
        if (is_writable($this->baselinePath)) {
            chmod($this->baselinePath, 0o644);
            self::markTestSkipped('The process writes a file with no write permission (running as root).');
        }

        $measured = false;
        try {
            $tester = $this->execute(['--force' => true], null, static function () use (&$measured): void {
                $measured = true;
            });
        } finally {
            chmod($this->baselinePath, 0o644);
        }

        self::assertSame(3, $tester->getStatusCode());
        self::assertFalse($measured);
        self::assertSame('do not touch', file_get_contents($this->baselinePath));
    }

    #[Test]
    public function itRefusesToForceInAReadOnlyParentBeforeAnalysis(): void
    {
        $parent = $this->tempDir . '/destination';
        mkdir($parent);
        $this->baselinePath = $parent . '/baseline.json';
        file_put_contents($this->baselinePath, 'do not touch');
        chmod($parent, 0o555);
        clearstatcache(true, $parent);
        if (is_writable($parent)) {
            chmod($parent, 0o755);
            self::markTestSkipped('The process writes a directory with no write permission (running as root).');
        }

        $measured = false;
        try {
            $tester = $this->execute(['--force' => true], null, static function () use (&$measured): void {
                $measured = true;
            });
        } finally {
            chmod($parent, 0o755);
        }

        self::assertSame(3, $tester->getStatusCode());
        self::assertFalse($measured);
        self::assertSame('do not touch', file_get_contents($this->baselinePath));
        self::assertFileDoesNotExist($this->baselinePath . '.lock');
    }

    #[Test]
    public function itReportsAnExposedWritableDestinationBeforeAnalysis(): void
    {
        $this->baselinePath = $this->tempDir . '/<info>baseline.json';
        file_put_contents($this->baselinePath, 'do not touch');
        chmod($this->tempDir, 0o777);

        try {
            $tester = $this->execute(['--force' => true]);
        } finally {
            chmod($this->tempDir, 0o700);
        }

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $directory = realpath($this->tempDir);
        self::assertIsString($directory);
        $warnings = explode("\n", $tester->getErrorOutput());
        $local = array_filter($warnings, static fn(string $line): bool => str_contains($line, " passes through {$directory},"));
        self::assertSame([
            "Baseline destination {$this->baselinePath} passes through {$directory}, which can be changed by others.",
        ], array_values($local));
    }

    /**
     * Every one of the five `baseline:*` commands prints this through the
     * shared `BaselineCommand` ladder rather than from its own body, so this
     * pins the seam for the family rather than just this one command's own
     * code.
     */
    #[Test]
    public function itPrintsTheDocsPointerAfterWritingTheBaseline(): void
    {
        $tester = $this->execute(['--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(ProductIdentity::pointerText(), $tester->getDisplay());
    }

    /**
     * The refusal is decided before the analysis and must still hold after
     * it.
     *
     * An analysis takes minutes; the neighbouring terminal takes seconds. A
     * check made only up front promises about a moment long past by the time
     * the file is written, and the file it would then overwrite is one this
     * run never decided to replace — the exact loss `--force` exists to make
     * deliberate.
     */
    #[Test]
    public function itRefusesToWriteOverAFileThatAppearedDuringTheAnalysis(): void
    {
        $tester = $this->execute([], null, function (): void {
            file_put_contents($this->baselinePath, 'written by somebody else');
        });

        self::assertSame(3, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertStringContainsString('appeared since it was read as absent', $tester->getErrorOutput());
        self::assertSame('written by somebody else', file_get_contents($this->baselinePath));
    }

    #[Test]
    public function itRefusesADanglingSymlinkWithoutForceAndLeavesItUntouched(): void
    {
        $target = $this->tempDir . '/missing-target.json';
        symlink($target, $this->baselinePath);

        $tester = $this->execute([]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('already exists', $tester->getErrorOutput());
        self::assertTrue(is_link($this->baselinePath));
        self::assertSame($target, readlink($this->baselinePath));
    }

    #[Test]
    public function itWritesThroughAClosedDanglingSymlinkUnderForce(): void
    {
        $target = $this->tempDir . '/missing-target.json';
        symlink($target, $this->baselinePath);

        $tester = $this->execute(['--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertTrue(is_link($this->baselinePath));
        self::assertSame($target, readlink($this->baselinePath));
        self::assertSame([1], self::countsOf(self::entriesOf($target)));
    }

    #[Test]
    public function itWritesThroughAClosedSymlinkUnderForceAndPreservesTheReferentMode(): void
    {
        $target = $this->tempDir . '/target.json';
        $contents = '{"owned": "by another process"}';
        file_put_contents($target, $contents);
        chmod($target, 0o600);
        symlink($target, $this->baselinePath);

        $tester = $this->execute(['--force' => true]);

        clearstatcache(true, $target);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertTrue(is_link($this->baselinePath));
        self::assertSame($target, readlink($this->baselinePath));
        self::assertSame([1], self::countsOf(self::entriesOf($target)));
        self::assertSame(0o600, fileperms($target) & 0o7777);
    }

    /**
     * A destination `--force` cannot snapshot is refused as input, with the
     * system's reason and before the analysis — not a PHP warning on stdout
     * and an internal error.
     */
    #[Test]
    public function itRefusesToForceOverAnUnreadableFileAsInput(): void
    {
        file_put_contents($this->baselinePath, 'do not touch');
        chmod($this->baselinePath, 0o000);

        if (is_readable($this->baselinePath)) {
            chmod($this->baselinePath, 0o644);
            self::markTestSkipped('The process reads a file with no permissions (running as root).');
        }

        $measured = false;

        try {
            $tester = $this->execute(['--force' => true], null, static function () use (&$measured): void {
                $measured = true;
            });
        } finally {
            chmod($this->baselinePath, 0o644);
        }

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('cannot open target', $tester->getErrorOutput());
        self::assertStringContainsString('Permission denied', $tester->getErrorOutput());
        self::assertFalse($measured, 'The run was measured before the unreadable destination was refused.');
        self::assertSame('do not touch', file_get_contents($this->baselinePath));
    }

    #[Test]
    public function itRefusesToForceOverADirectoryAsInput(): void
    {
        mkdir($this->baselinePath);

        $tester = $this->execute(['--force' => true]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('target is a directory', $tester->getErrorOutput());
        self::assertDirectoryExists($this->baselinePath);
    }

    /**
     * The same window on the `--force` path, where the decision was "replace
     * *this* file" rather than "create one".
     *
     * Here the writer's own compare-and-swap token carries the decision into
     * the lock it holds across the rename, so the refusal comes from the
     * write itself rather than from a check in front of it.
     */
    #[Test]
    public function itRefusesToForceOverAFileRewrittenDuringTheAnalysis(): void
    {
        file_put_contents($this->baselinePath, 'the file the decision was about');

        $tester = $this->execute(['--force' => true], null, function (): void {
            file_put_contents($this->baselinePath, 'somebody else got here first');
        });

        self::assertSame(3, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertStringContainsString('changed since it was read', $tester->getErrorOutput());
        self::assertSame('somebody else got here first', file_get_contents($this->baselinePath));
    }

    /**
     * The ratchet default writes no `mode` key at all: an entry without one
     * *is* a ratchet entry, and spelling the default would make its absence
     * mean something else in every file already written.
     */
    #[Test]
    public function itWritesNoModeKeyByDefault(): void
    {
        $tester = $this->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        foreach (self::entriesOf($this->baselinePath) as $entry) {
            self::assertArrayNotHasKey('mode', $entry);
        }
    }

    #[Test]
    public function itWritesModeSuppressOnEveryEntryWhenAsked(): void
    {
        $tester = $this->execute(['--mode' => 'suppress']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $entries = self::entriesOf($this->baselinePath);
        self::assertNotSame([], $entries);

        foreach ($entries as $entry) {
            self::assertSame('suppress', $entry['mode'] ?? null);
        }
    }

    #[Test]
    public function itRejectsAModeItDoesNotKnow(): void
    {
        $tester = $this->execute(['--mode' => 'ratched']);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Unknown --mode value', $tester->getErrorOutput());
        self::assertFileDoesNotExist($this->baselinePath);
    }

    /**
     * A run whose findings all sit on channels no rule declares writes an
     * empty baseline. Reporting only "0 entries written" would send the user
     * straight into a `check` that reports everything they believed they had
     * just accepted, with nothing anywhere to explain it.
     */
    #[Test]
    public function itNamesTheGroupsItCouldNotCapture(): void
    {
        $tester = $this->execute([], [self::finding('no-such-rule', 'no-such-rule')]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('were not recorded and will be reported again', $tester->getDisplay());
        self::assertStringContainsString('no rule declares the channel', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $options
     * @param ?list<Finding> $findings
     * @param ?Closure(): void $duringAnalysis what happens to the world while the run is
     *                                         measuring — the window the overwrite decision
     *                                         has to survive
     */
    private function execute(array $options, ?array $findings = null, ?Closure $duringAnalysis = null): CommandTester
    {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $errorStream = new ErrorStream();

        $command = new BaselineGenerateCommand(
            new StubBaselineRun(
                $findings ?? [self::finding('code-smell.goto', 'code-smell.goto')],
                ['src'],
                AbsolutePath::fromString($this->tempDir),
                onMeasure: $duringAnalysis,
            ),
            new BaselineGenerator($declarations, new FixedClock()),
            new BaselineWriter(),
            $errorStream,
        );
        $command->setRefusalPresenter(new RefusalPresenter($errorStream));

        $tester = new CommandTester($command);
        $tester->execute(
            ['baseline' => $this->baselinePath, 'paths' => ['src'], ...$options],
            ['capture_stderr_separately' => true],
        );

        return $tester;
    }

    private static function finding(string $ruleName, string $code): Finding
    {
        $path = RelativePath::fromString('src/Legacy.php');
        $symbol = SymbolPath::forFile($path);

        return new Finding(
            location: new Location($path, 3),
            subject: MetricSubject::aggregate($symbol),
            symbolPath: $symbol,
            ruleName: $ruleName,
            code: $code,
            message: 'finding',
            severity: Severity::Warning,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function entriesOf(string $path): array
    {
        /** @var array{entries: array<string, list<array<string, mixed>>>} $data */
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);

        $entries = [];
        foreach ($data['entries'] as $forSymbol) {
            foreach ($forSymbol as $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param list<array<string, mixed>> $entries
     *
     * @return list<int>
     */
    private static function countsOf(array $entries): array
    {
        return array_map(static fn(array $entry): int => (int) $entry['count'], $entries);
    }
}
