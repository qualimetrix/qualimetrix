<?php

declare(strict_types=1);

namespace QmxFindingGate;

use Qualimetrix\Subprocess\GitProcessEnvironment;

/** One supervised case worker, drained by the bounded scheduler. */
final class ProcessHandle
{
    private const TERMINATION_GRACE_MICROSECONDS = 300_000;

    /**
     * How long a freshly started child may take to reach its own process group.
     *
     * Its own value, not the termination grace it used to borrow. The two only
     * look alike: after SIGTERM the wait is a *budget* a stuck child spends in
     * full, so it must stay small, while this one is a condition met in
     * microseconds on an idle machine and never waited out — the loop leaves as
     * soon as `posix_setsid()` lands. Sharing 0.3 s made a loaded machine fail
     * to start a child at all: measured 2026-09-14 at load average 6-9 on 14
     * cores, four of six concurrent runs died on "Cannot isolate the process
     * group", and the same runs passed one at a time.
     */
    private const GROUP_ISOLATION_DEADLINE_MICROSECONDS = 5_000_000;

    /**
     * How long a refused signal may settle before it counts as a refusal.
     *
     * macOS answers EPERM, not ESRCH, for a group holding only zombies. That
     * lasts from the last member's exit until it is reaped: a few
     * milliseconds for a descendant, and until this process reads the status
     * for the leader.
     */
    private const GROUP_REFUSAL_SETTLE_MICROSECONDS = 1_000_000;

    private const EPERM = 1;
    private const ESRCH = 3;

    private static bool $supervisionChecked = false;

    /** @var array<int, resource> */
    private array $open;

    /** @var array<int, string> */
    private array $captured = [1 => '', 2 => ''];

    private ?int $exit = null;

    private float $startedAt;

    private int $processGroup;

    /**
     * @param resource $handle
     * @param array<int, resource> $pipes
     */
    private function __construct(private $handle, array $pipes, int $processGroup)
    {
        $this->open = [1 => $pipes[1], 2 => $pipes[2]];
        $this->startedAt = (hrtime(true) / 1_000_000_000);
        $this->processGroup = $processGroup;

        foreach ($this->open as $pipe) {
            stream_set_blocking($pipe, false);
        }
    }

    /**
     * @param list<string> $command
     * @param array<string,string> $environmentAdditions
     */
    public static function start(array $command, string $workingDirectory, array $environmentAdditions = []): self
    {
        self::ensureProcessTreeSupervision();

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $environment = [
            'PATH' => (string) getenv('PATH'),
            'HOME' => (string) getenv('HOME'),
            'LC_ALL' => 'C',
            'TZ' => 'UTC',
            'COLUMNS' => '120',
            'NO_COLOR' => '1',
            'TMPDIR' => (string) getenv('TMPDIR'),
            ...self::inheritedGitConfiguration(),
        ];
        foreach ($environmentAdditions as $key => $value) {
            if (!\is_string($key) || $key === '' || str_contains($key, '=') || str_contains($key, "\0")
                || !\is_string($value) || str_contains($value, "\0")) {
                throw new GateError('Child environment additions must be named string values.');
            }
            if (\array_key_exists($key, $environment)) {
                throw new GateError('Cannot replace the fixed child environment key ' . $key . '.');
            }
        }
        $cacheHome = getenv('XDG_CACHE_HOME');
        if ($cacheHome !== false) {
            $environment['XDG_CACHE_HOME'] = $cacheHome;
        }
        $handle = proc_open(self::groupedCommand($command), $descriptors, $pipes, $workingDirectory, [...$environment, ...$environmentAdditions]);

        if (!\is_resource($handle)) {
            throw new GateError(\sprintf('Cannot start %s.', implode(' ', $command)));
        }

        $status = proc_get_status($handle);
        $pid = $status['pid'];

        if ($pid < 2) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($handle);

            throw new GateError(\sprintf('Cannot supervise %s: invalid process id.', implode(' ', $command)));
        }

        self::waitForOwnProcessGroup($handle, $pid, $command);

        return new self($handle, $pipes, $pid);
    }

    /** @return array<string, string> */
    public static function inheritedGitConfiguration(): array
    {
        $parent = getenv();
        if ($parent === false) {
            throw new GateError('Cannot read the parent environment.');
        }

        return GitProcessEnvironment::forChild($parent);
    }

    /** @return list<resource> */
    public function openStreams(): array
    {
        return array_values($this->open);
    }

    public function drain(): void
    {
        foreach ($this->open as $stream => $pipe) {
            $chunk = fread($pipe, 65536);

            if (\is_string($chunk) && $chunk !== '') {
                $this->captured[$stream] .= $chunk;
            }

            if (feof($pipe)) {
                fclose($pipe);
                unset($this->open[$stream]);
            }
        }

        if ($this->exit === null && \is_resource($this->handle)) {
            $status = proc_get_status($this->handle);

            if ($status['running'] === false) {
                $this->exit = $status['exitcode'];
            }
        }
    }

    public function settled(): bool
    {
        return $this->open === [] && $this->exit !== null;
    }

    /** @return array{stdout: string, stderr: string, exit: int} */
    public function reap(): array
    {
        if ($this->exit === null) {
            throw new GateError('Cannot reap a case worker before it exits.');
        }

        if (\is_resource($this->handle)) {
            proc_close($this->handle);
        }

        return ['stdout' => $this->captured[1], 'stderr' => $this->captured[2], 'exit' => $this->exit];
    }

    public function age(): float
    {
        return (hrtime(true) / 1_000_000_000) - $this->startedAt;
    }

    public function terminate(): void
    {
        if (!\is_resource($this->handle)) {
            return;
        }

        $this->signalProcessGroup(\defined('SIGTERM') ? \SIGTERM : 15);

        $this->waitForExit(self::TERMINATION_GRACE_MICROSECONDS);
        $this->signalProcessGroup(\defined('SIGKILL') ? \SIGKILL : 9);
        $this->waitForExit(self::TERMINATION_GRACE_MICROSECONDS);
        self::waitForProcessGroupExit($this->processGroup, self::TERMINATION_GRACE_MICROSECONDS);

        if ($this->settled()) {
            $this->reap();
        }
    }

    private function waitForExit(int $microseconds): void
    {
        $deadline = (hrtime(true) / 1_000_000_000) + ($microseconds / 1_000_000);

        do {
            $this->drain();

            if ($this->settled()) {
                return;
            }

            usleep(10_000);
        } while ((hrtime(true) / 1_000_000_000) < $deadline);
    }

    private static function ensureProcessTreeSupervision(): void
    {
        if (self::$supervisionChecked) {
            return;
        }

        if (!\extension_loaded('posix')) {
            throw new GateError('Process supervision requires the PHP POSIX extension.');
        }

        self::$supervisionChecked = true;
    }

    /** @param list<string> $command
     * @return list<string>
     */
    private static function groupedCommand(array $command): array
    {
        $launcher = <<<'PHP'
            if (posix_setsid() < 0) {
                fwrite(STDERR, "finding-gate: cannot create an isolated process group.\n");
                exit(125);
            }
            $process = proc_open(array_slice($argv, 1), [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
            if (!is_resource($process)) {
                fwrite(STDERR, "finding-gate: cannot start the supervised command.\n");
                exit(125);
            }
            exit(proc_close($process));
            PHP;

        return [\PHP_BINARY, '-r', $launcher, ...$command];
    }

    /** @param resource $handle
     * @param list<string> $command
     */
    private static function waitForOwnProcessGroup($handle, int $pid, array $command): void
    {
        $deadline = (hrtime(true) / 1_000_000_000) + (self::GROUP_ISOLATION_DEADLINE_MICROSECONDS / 1_000_000);

        do {
            if (@posix_getpgid($pid) === $pid) {
                return;
            }

            $status = proc_get_status($handle);
            if ($status['running'] === false) {
                return;
            }

            usleep(1_000);
        } while ((hrtime(true) / 1_000_000_000) < $deadline);

        proc_terminate($handle);

        throw new GateError(\sprintf('Cannot isolate the process group for %s.', implode(' ', $command)));
    }

    private function signalProcessGroup(int $signal): void
    {
        $deadline = (hrtime(true) / 1_000_000_000) + (self::GROUP_REFUSAL_SETTLE_MICROSECONDS / 1_000_000);

        while (!@posix_kill(-$this->processGroup, $signal)) {
            $error = posix_get_last_error();
            if ($error === self::ESRCH) {
                return;
            }
            if ($error !== self::EPERM || (hrtime(true) / 1_000_000_000) >= $deadline) {
                throw new GateError(\sprintf('Cannot signal process group %d: %s.', $this->processGroup, posix_strerror($error)));
            }

            $this->drain();
            usleep(1_000);
        }
    }

    private static function waitForProcessGroupExit(int $processGroup, int $microseconds): void
    {
        $deadline = (hrtime(true) / 1_000_000_000) + ($microseconds / 1_000_000);

        do {
            if (!@posix_kill(-$processGroup, 0) && posix_get_last_error() !== self::EPERM) {
                return;
            }

            usleep(10_000);
        } while ((hrtime(true) / 1_000_000_000) < $deadline);

        throw new GateError(\sprintf('Process group %d survived SIGKILL.', $processGroup));
    }
}
