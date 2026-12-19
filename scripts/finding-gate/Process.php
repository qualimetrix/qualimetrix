<?php

declare(strict_types=1);

namespace QmxFindingGate;

final class Process
{
    private const COMMAND_DEADLINE_SECONDS = 300;

    private const HEARTBEAT_SECONDS = 30;

    private const POLL_MICROSECONDS = 200_000;

    // Keep the first 200 ms status check: doubling through 128 ms would move it to 255 ms.
    private const EXIT_WAITS = [1_000, 2_000, 4_000, 8_000, 16_000, 32_000, 64_000, 73_000];

    /**
     * @param list<string> $command
     * @param array<string,string> $environmentAdditions
     *
     * @return array{stdout: string, stderr: string, exit: int}
     */
    public static function run(
        array $command,
        string $workingDirectory,
        float $deadlineSeconds = self::COMMAND_DEADLINE_SECONDS,
        array $environmentAdditions = [],
    ): array {
        $description = implode(' ', $command);
        $process = ProcessHandle::start($command, $workingDirectory, $environmentAdditions);
        $lastHeartbeatAt = (hrtime(true) / 1_000_000_000);
        $exitPoll = 0;

        try {
            while (!$process->settled()) {
                self::poll($process, $exitPoll);
                $now = (hrtime(true) / 1_000_000_000);

                if ($process->age() >= $deadlineSeconds) {
                    throw new GateError(\sprintf(
                        'Timed out after %.1f seconds while running %s.',
                        $deadlineSeconds,
                        $description,
                    ));
                }

                if ($now - $lastHeartbeatAt >= self::HEARTBEAT_SECONDS) {
                    fwrite(\STDERR, \sprintf(
                        "finding-gate: still running %s (%ds).\n",
                        $description,
                        (int) $process->age(),
                    ));
                    $lastHeartbeatAt = $now;
                }
            }
        } catch (GateError $error) {
            $process->terminate();

            throw $error;
        }

        return $process->reap();
    }

    /** One of the three points where an interrupt is acted on; see {@see Interruption::raiseIfRequested()}. */
    private static function poll(ProcessHandle $process, int &$exitPoll): void
    {
        Interruption::raiseIfRequested();

        $read = $process->openStreams();

        if ($read !== []) {
            $write = $except = [];
            @stream_select($read, $write, $except, 0, self::POLL_MICROSECONDS);
        } else {
            // EOF can precede exit by microseconds, but a child can also close both pipes and hang.
            usleep(self::EXIT_WAITS[$exitPoll++] ?? self::POLL_MICROSECONDS);
        }

        $process->drain();
    }
}
