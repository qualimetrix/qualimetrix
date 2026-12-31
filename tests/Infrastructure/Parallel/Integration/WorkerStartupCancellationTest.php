<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Parallel\WorkerContextFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(StagedSignalGuard::class)]
#[CoversClass(WorkerContextFactory::class)]
#[CoversClass(WorkerPool::class)]
final class WorkerStartupCancellationTest extends TestCase
{
    #[Test]
    #[TestWith(['first', 'SIGINT'])]
    #[TestWith(['second', 'SIGTERM'])]
    #[TestWith(['shutdown', 'SIGINT'])]
    public function itCancelsWithoutWaitingForABlockedWorker(string $phase, string $signalName): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill') || WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Requires process workers and POSIX signals.');
        }
        $signal = $signalName === 'SIGINT' ? \SIGINT : \SIGTERM;
        // A long inherited TMPDIR can exhaust the Unix socket path budget before the probe.
        $parent = \strlen(sys_get_temp_dir()) <= 68 ? sys_get_temp_dir() : '/tmp';
        $root = $parent . '/ws-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root, 0700));
        $fs = new Filesystem();
        $fs->mkdir([$root . '/tmp', $root . '/src'], 0700);
        $scan = getenv('PHP_INI_SCAN_DIR');
        $process = new Process([
            \PHP_BINARY, '-d', 'sys_temp_dir=' . $root . '/tmp', \dirname(__DIR__, 4) . '/bin/qmx',
            'check', 'src', '--workers=2', '--no-cache', '--no-progress', '--format=json', '--output=report.json',
        ], $root, [
            'PHP_INI_SCAN_DIR' => ($scan === false ? '' : $scan) . \PATH_SEPARATOR . $root,
            'QMX_WORKER_NOTE_NONCE' => false,
            'QMX_TEST_HOLD_PHASE' => $phase,
        ]);
        try {
            for ($i = 0; $i < 100; ++$i) {
                file_put_contents($root . "/src/A{$i}.php", "<?php class A{$i} {}");
            }
            file_put_contents($root . '/report.json', 'previous');
            file_put_contents($root . '/hold.ini', 'auto_prepend_file="' . $root . '/hold.php"');
            if ($phase === 'second') {
                touch($root . '/skip-first');
            }
            // Block before the IPC handshake or after Amp has sent the final result.
            file_put_contents($root . '/hold.php', <<<'PHP'
                <?php
                if (getenv('QMX_WORKER_NOTE_NONCE') === false) {
                    return;
                }
                if (is_file(__DIR__ . '/skip-first')) {
                    unlink(__DIR__ . '/skip-first');
                    return;
                }
                $hold = static function (): void {
                    if (!@mkdir(__DIR__ . '/held')) {
                        return;
                    }
                    file_put_contents(__DIR__ . '/pid', (string) getmypid());
                    rename(__DIR__ . '/pid', __DIR__ . '/ready');
                    sleep(8);
                };
                if (getenv('QMX_TEST_HOLD_PHASE') === 'shutdown') {
                    register_shutdown_function($hold);
                } else {
                    $hold();
                }
                PHP);
            $process->setTimeout(12);
            $process->start();
            $deadline = microtime(true) + 8;
            while (!is_file($root . '/ready') && $process->isRunning() && microtime(true) < $deadline) {
                usleep(10_000);
            }
            self::assertFileExists($root . '/ready', $process->getErrorOutput());
            $pid = (int) file_get_contents($root . '/ready');
            self::assertGreaterThan(0, $pid);
            $sent = microtime(true);
            $process->signal($signal);
            self::assertSame(128 + $signal, $process->wait(), $process->getErrorOutput());
            self::assertLessThan(3.0, microtime(true) - $sent, 'Cancellation waited for the blocked worker.');
            self::assertFalse(posix_kill($pid, 0));
            self::assertSame('previous', file_get_contents($root . '/report.json'));
            self::assertSame([], glob($root . '/.qmx-*'));
            self::assertSame(['.', '..'], scandir($root . '/tmp'));
        } finally {
            $process->stop(0);
            $fs->remove($root);
        }
    }
}
