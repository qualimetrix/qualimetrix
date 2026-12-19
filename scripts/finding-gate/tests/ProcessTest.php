<?php

declare(strict_types=1);

namespace QmxFindingGate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use QmxFindingGate\Fs;
use QmxFindingGate\GateError;
use QmxFindingGate\Process;
use QmxFindingGate\ProcessHandle;

final class ProcessTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__) . '/classes.php';
    }

    #[Test]
    public function itPassesAdditionsToTheChildWhilePreservingFixedAndParentEnvironment(): void
    {
        $before = getenv('XDG_CACHE_HOME');
        $inherited = Process::run([\PHP_BINARY, '-r', 'echo getenv("XDG_CACHE_HOME");'], __DIR__);
        self::assertSame(0, $inherited['exit'], $inherited['stderr']);
        self::assertSame($before, $inherited['stdout']);
        $run = Process::run([\PHP_BINARY, '-r', 'echo json_encode([getenv("XDG_CACHE_HOME"),getenv("LC_ALL"),getenv("TZ")]);'], __DIR__, environmentAdditions: ['XDG_CACHE_HOME' => '/tmp/gate-child-cache']);
        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertSame('["\/tmp\/gate-child-cache","C","UTC"]', $run['stdout']);
        self::assertSame($before, getenv('XDG_CACHE_HOME'));
    }

    #[Test]
    public function itBacksOffOnlyUntilExitIsKnownAndRestartsForEachCommand(): void
    {
        // The launcher can keep the pipes open until it exits. Force the opposite
        // ordering without depending on the OS scheduling the parent first.
        $script = <<<'PHP'
            namespace QmxFindingGate;

            function usleep(int $delay): void
            {
                ProcessHandle::$waits[] = $delay;
            }

            final class ProcessHandle
            {
                public static array $waits;
                private float $observed = 0;

                public static function start(...$args): self
                {
                    self::$waits = [];
                    return new self();
                }

                public function openStreams(): array { return []; }
                public function settled(): bool { return $this->observed >= $GLOBALS['exitAt']; }
                public function drain(): void { $this->observed = $this->age(); }
                public function age(): float { return array_sum(self::$waits) / 1_000_000; }
                public function terminate(): void { echo 'terminated:'; }
                public function reap(): array { return self::$waits; }
            }

            require $argv[1] . '/GateError.php';
            require $argv[1] . '/Interruption.php';
            require $argv[1] . '/Process.php';
            foreach ([[0.6, 1.0], [0.15, 0.22], [0.2, 0.2], [1.0, 0.1]] as [$exitAt, $limit]) {
                try {
                    echo json_encode(Process::run(['probe'], '.', $limit)), "\n";
                } catch (GateError $error) {
                    echo $error->getMessage(), ':', json_encode(ProcessHandle::$waits), "\n";
                }
            }
            PHP;

        $run = Process::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__)], __DIR__);
        self::assertSame(0, $run['exit'], $run['stderr']);
        $first = '[1000,2000,4000,8000,16000,32000,64000,73000';
        $sequence = $first . ",200000,200000]\n" . $first . "]\n";
        $boundary = 'terminated:Timed out after 0.2 seconds while running probe.:' . $first . "]\n";
        $timeout = "terminated:Timed out after 0.1 seconds while running probe.:[1000,2000,4000,8000,16000,32000,64000]\n";
        self::assertSame($sequence . $boundary . $timeout, $run['stdout']);

        $exit = Process::run([\PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err"); exit(7);'], __DIR__);
        self::assertSame(['stdout' => 'out', 'stderr' => 'err', 'exit' => 7], $exit);
    }

    #[Test]
    public function itRefusesAChildThatClosedBothPipesBeforeHangingAtTheDeadline(): void
    {
        $startedAt = hrtime(true) / 1_000_000_000;
        try {
            Process::run([\PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); usleep(2000000);'], __DIR__, 0.1);
            self::fail('A child that closed its pipes outlived the deadline unrefused.');
        } catch (GateError $error) {
            self::assertStringContainsString('Timed out after 0.1 seconds', $error->getMessage());
        }

        self::assertLessThan(1.5, hrtime(true) / 1_000_000_000 - $startedAt, 'the deadline fell through to an unbounded wait for the child');
    }

    #[Test]
    public function itLeavesNoChildThatATermHandlerSpawnedBehindTheDeadline(): void
    {
        $root = Fs::temporaryDirectory('process-group-test-');
        $pidPath = $root . '/late-child.pid';
        $script = <<<'SH'
            trap 'sleep 30 & echo $! > "$1"; exit 0' TERM
            while :; do sleep 1; done
            SH;
        try {
            try {
                Process::run(['/bin/sh', '-c', $script, 'finding-gate-process-group-test', $pidPath], __DIR__, 0.1);
            } catch (GateError) {
                // The deadline is what terminates the group.
            }
            $deadline = hrtime(true) / 1_000_000_000 + 0.5;
            while (!is_file($pidPath) && hrtime(true) / 1_000_000_000 < $deadline) {
                usleep(10_000);
            }
            $pid = (int) (is_file($pidPath) ? Fs::read($pidPath) : '0');
            self::assertGreaterThan(1, $pid, 'the TERM handler never spawned the late child');

            $deadline = hrtime(true) / 1_000_000_000 + 0.5;
            while (@posix_kill($pid, 0) && hrtime(true) / 1_000_000_000 < $deadline) {
                usleep(10_000);
            }
            self::assertFalse(@posix_kill($pid, 0), 'the late child outlived the supervised group');
        } finally {
            Fs::removeRecursively($root);
        }
    }

    #[Test]
    public function itMeasuresChildAgeInSecondsWhenWallTimeMovesBackwards(): void
    {
        $script = <<<'PHP'
            namespace QmxFindingGate;

            $monotonicReads = 0;
            $wallReads = 0;

            function hrtime(bool $asNumber = false): int
            {
                global $monotonicReads;

                return 10_000_000_000 + 1_250_000_000 * $monotonicReads++;
            }

            function microtime(bool $asFloat = false): float
            {
                global $wallReads;

                return 100.0 - 1.25 * $wallReads++;
            }

            require $argv[1];
            $type = new \ReflectionClass(ProcessHandle::class);
            $child = $type->newInstanceWithoutConstructor();
            $pipes = [1 => fopen('php://temp', 'w+'), 2 => fopen('php://temp', 'w+')];
            $type->getConstructor()->invoke($child, null, $pipes, 0);
            $age = $child->age();

            foreach ($pipes as $pipe) {
                fclose($pipe);
            }

            echo json_encode(['age' => $age, 'monotonicReads' => $monotonicReads, 'wallReads' => $wallReads], JSON_THROW_ON_ERROR);
            PHP;

        $run = Process::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__) . '/ProcessHandle.php'], __DIR__);
        self::assertSame(0, $run['exit'], $run['stderr']);
        $measurement = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1.25, $measurement['age']);
        self::assertSame(2, $measurement['monotonicReads']);
        self::assertSame(0, $measurement['wallReads']);
    }

    #[Test]
    public function itTransportsGitConfigurationVerbatimAndLeavesValidationToGit(): void
    {
        $names = ['GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_weird', 'GIT_CONFIG_VALUE_weird', 'GIT_CONFIG_PARAMETERS'];
        $before = [];
        foreach ($names as $name) {
            $before[$name] = getenv($name);
        }

        try {
            putenv('GIT_CONFIG_COUNT=not-a-number');
            putenv('GIT_CONFIG_KEY_weird=maintenance.auto');
            putenv('GIT_CONFIG_VALUE_weird=false');
            putenv('GIT_CONFIG_PARAMETERS=must-not-be-inherited');

            $probe = Process::run([
                \PHP_BINARY,
                '-r',
                'echo json_encode([getenv("GIT_CONFIG_COUNT"), getenv("GIT_CONFIG_KEY_weird"), getenv("GIT_CONFIG_VALUE_weird"), getenv("GIT_CONFIG_PARAMETERS")]);',
            ], __DIR__);
            self::assertSame(0, $probe['exit'], $probe['stderr']);
            self::assertSame('["not-a-number","maintenance.auto","false",false]', $probe['stdout']);

            $git = Process::run(['git', 'config', '--get', 'maintenance.auto'], __DIR__);
            self::assertNotSame(0, $git['exit']);
            self::assertStringContainsString('GIT_CONFIG_COUNT', $git['stderr']);
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /** @return iterable<string,array{string}> */
    public static function fixedKeys(): iterable
    {
        foreach (['PATH', 'HOME', 'LC_ALL', 'TZ', 'COLUMNS', 'NO_COLOR', 'TMPDIR'] as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('fixedKeys')]
    public function itRefusesReplacingAFixedChildEnvironmentKey(string $key): void
    {
        $this->expectException(GateError::class);
        $this->expectExceptionMessage('fixed child environment');
        Process::run([\PHP_BINARY, '-r', 'exit(0);'], __DIR__, environmentAdditions: [$key => 'replacement']);
    }

    #[Test]
    public function itRefusesReplacingEveryInheritedGitConfigurationKey(): void
    {
        $configuration = ProcessHandle::inheritedGitConfiguration();
        self::assertNotEmpty($configuration);

        foreach (array_keys($configuration) as $key) {
            try {
                Process::run([\PHP_BINARY, '-r', 'exit(0);'], __DIR__, environmentAdditions: [$key => 'replacement']);
                self::fail('The inherited Git configuration key was replaceable: ' . $key);
            } catch (GateError $error) {
                self::assertStringContainsString('fixed child environment key ' . $key, $error->getMessage());
            }
        }
    }
}
