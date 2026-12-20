<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\Baseline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(BaselineCommand::class)]
final class BaselineCommandTest extends TestCase
{
    #[Test]
    public function itPreservesTheActionFailureUnlessCleanupIsTheOnlyFailure(): void
    {
        $this->checkCleanup(false);
    }

    #[Test]
    public function itHonoursAnInterruptionDuringFailedDiscardAndRestoresSignalHandling(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $this->checkCleanup(true);
    }

    private function checkCleanup(bool $interrupt): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function unlink($path) {
        ++$GLOBALS['attempts'];
        if ($GLOBALS['interrupt']) {
            posix_kill(getmypid(), SIGTERM);
        }
        return false;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
    use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
    use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
    use Symfony\Component\Console\Input\ArrayInput;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\BufferedOutput;
    use Symfony\Component\Console\Output\OutputInterface;

    require $argv[1];
    $interrupt = $argv[2] === 'signal';
    if ($interrupt) {
        pcntl_async_signals(false);
    }
    $command = new class('baseline:test') extends BaselineCommand {
        public string $action;

        protected function doExecute(InputInterface $input, OutputInterface $output): int
        {
            return $this->withPreparedTarget(TargetPath::resolve('baseline.json'), $output, function (): int {
                return match ($this->action) {
                    'primary' => throw new RuntimeException('original action failure'),
                    'incomplete' => 4,
                    'success' => 0,
                };
            });
        }
    };
    $command->setRefusalPresenter(new RefusalPresenter(new ErrorStream()));
    foreach (['primary', 'incomplete', 'success'] as $action) {
        $command->action = $action;
        foreach ([false, true] as $broken) {
            if ($action === 'success' && !$interrupt && $broken) {
                continue;
            }
            $attempts = 0;
            $output = new class extends BufferedOutput {
                public int $diagnostics = 0;

                protected function doWrite(string $message, bool $newline): void
                {
                    if (str_contains($message, 'cannot remove the temporary file')) {
                        ++$this->diagnostics;
                        if ($GLOBALS['broken']) {
                            throw new RuntimeException('diagnostic delivery failed');
                        }
                    }
                    parent::doWrite($message, $newline);
                }
            };
            $exit = $command->run(new ArrayInput([]), $output);
            if ($interrupt && (pcntl_async_signals() || pcntl_signal_get_handler(SIGINT) !== SIG_DFL
                || pcntl_signal_get_handler(SIGTERM) !== SIG_DFL)) {
                throw new LogicException('Signal guard leaked');
            }
            $text = $output->fetch();
            $results[] = [$action, $broken, $exit, $attempts, $output->diagnostics,
                str_contains($text, 'original action failure'), str_contains($text, 'cannot remove the temporary file')];
        }
    }
    echo json_encode($results, JSON_THROW_ON_ERROR);
}
PHP;
        $directory = sys_get_temp_dir() . '/qmx-baseline-cleanup-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $interrupt ? 'signal' : 'ordinary',
            ], $directory);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            $expected = [];
            foreach (['primary' => 5, 'incomplete' => 4, 'success' => 3] as $action => $code) {
                $exit = $interrupt ? 128 + \SIGTERM : $code;
                $primary = !$interrupt && $action === 'primary';
                $expected[] = [$action, false, $exit, 1, 1, $primary, true];
                if ($interrupt || $action !== 'success') {
                    $expected[] = [$action, true, $exit, 1, 1, $primary, false];
                }
            }
            self::assertSame($expected, json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR));
        } finally {
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }
}
