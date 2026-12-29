<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Parallel\WorkerContextFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerIpc;
use Qualimetrix\Infrastructure\Parallel\WorkerNotes;
use Qualimetrix\Infrastructure\Parallel\WorkerRequest;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass(WorkerContextFactory::class)]
#[CoversClass(WorkerIpc::class)]
final class WorkerContextFactoryTest extends TestCase
{
    #[Test]
    #[TestWith(['w[1]'])]
    #[TestWith(['w?'])]
    #[TestWith(['w*'])]
    public function itRemovesOnlyItsStartupLogsUnderALiteralTemporaryDirectory(string $name): void
    {
        if (\DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Literal wildcard filenames require a POSIX host.');
        }
        $root = self::shortRoot();
        $directory = $root . '/' . $name;
        $sibling = $root . '/w1';
        mkdir($directory, 0700, true);
        mkdir($sibling, 0700);
        $script = $root . '/worker.php';
        file_put_contents($script, '<?php error_log("real worker startup"); return static fn(): int => 7;');
        $coordinator = <<<'PHP'
require $argv[1];
$notes = new \Qualimetrix\Infrastructure\Parallel\WorkerNotes(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream());
$factory = new \Qualimetrix\Infrastructure\Parallel\WorkerContextFactory(new \Qualimetrix\Infrastructure\Parallel\WorkerRequest(2), $notes, new \Psr\Log\NullLogger());
$directory = (new \ReflectionProperty($factory, 'directory'))->getValue($factory);
$sibling = $argv[3] . '/' . basename($directory);
mkdir($sibling, 0700);
$siblingLog = $sibling . '/start-aaaaaaaaaaaaaaaa.log';
file_put_contents($siblingLog, 'KEEP SIBLING');
try {
    $context = $factory->start($argv[2]);
    $answer = $context->join();
    $files = array_values(array_diff(scandir($directory), ['.', '..']));
    $diagnostic = file_get_contents($directory . '/' . $files[0]);
} finally {
    $factory->close();
}
echo json_encode(['answer' => $answer, 'diagnostic' => $diagnostic, 'closed' => !is_dir($directory), 'siblingExists' => is_file($siblingLog)], JSON_THROW_ON_ERROR);
PHP;
        try {
            $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'sys_temp_dir=' . $directory, '-r', $coordinator, \dirname(__DIR__, 4) . '/vendor/autoload.php', $script, $sibling]);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $record = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(7, $record['answer']);
            self::assertStringContainsString('real worker startup', $record['diagnostic']);
            self::assertTrue($record['closed']);
            self::assertTrue($record['siblingExists']);
            self::assertSame('', $process->getErrorOutput());
        } finally {
            self::removeRoot($root);
        }
    }

    #[Test]
    #[TestWith([60])]
    #[TestWith([61])]
    #[TestWith([63])]
    #[TestWith([80, true])]
    #[TestWith([88])]
    #[TestWith([89, true])]
    #[TestWith([92])]
    #[TestWith([93, true])]
    public function itBoundsTheUnixSocketBeforeStartingAndRemovesOnlyItsOwnEntries(int $bytes, bool $multibyte = false): void
    {
        if (\DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Unix socket path limits require a POSIX host.');
        }
        $root = self::shortRoot();
        $prefix = $root . '/' . ($multibyte ? 'é' : '');
        $directory = str_pad($prefix, $bytes, 'x');
        mkdir($directory, 0700, true);
        $script = $root . '/worker.php';
        file_put_contents($script, '<?php return static fn(): string => AMP_CONTEXT;');
        $control = $directory . '/amp-parallel-ipc-existing.s';
        file_put_contents($control, 'keep');
        $coordinator = <<<'PHP'
require $argv[1];
$notes = new \Qualimetrix\Infrastructure\Parallel\WorkerNotes(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream());
try {
    $factory = new \Qualimetrix\Infrastructure\Parallel\WorkerContextFactory(new \Qualimetrix\Infrastructure\Parallel\WorkerRequest(2, '--workers=2'), $notes, new \Psr\Log\NullLogger());
} catch (\Qualimetrix\Infrastructure\Parallel\WorkerStartFailure $failure) {
    echo $failure->getMessage();
    exit(3);
}
try {
    $sockets = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(sys_get_temp_dir(), FilesystemIterator::SKIP_DOTS)) as $entry) {
        if ($entry->getType() === 'socket') {
            $sockets[] = [$entry->getPath(), fileperms($entry->getPath()) & 0777];
        }
    }
    echo json_encode([$factory->start($argv[2])->join(), $factory->start($argv[2])->join(), $sockets], JSON_THROW_ON_ERROR);
} finally {
    $factory->close();
    $factory->close();
}
PHP;
        try {
            self::assertSame($bytes, \strlen($directory));
            $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'sys_temp_dir=' . $directory, '-r', $coordinator, \dirname(__DIR__, 4) . '/vendor/autoload.php', $script]);
            $process->run();
            self::assertSame('', $process->getErrorOutput());
            if ($bytes > (\PHP_OS_FAMILY === 'Linux' ? 92 : 88)) {
                self::assertSame(3, $process->getExitCode(), $process->getOutput());
                self::assertStringContainsString($directory, $process->getOutput());
                self::assertStringContainsString('sys_temp_dir', $process->getOutput());
                self::assertStringContainsString('TMPDIR', $process->getOutput());
                self::assertStringContainsString('--workers=2', $process->getOutput());
            } else {
                self::assertSame(0, $process->getExitCode(), $process->getOutput());
                [$first, $second, $sockets] = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame(['process', 'process'], [$first, $second]);
                self::assertCount(1, $sockets);
                self::assertSame($directory, \dirname($sockets[0][0]));
                self::assertSame(0700, $sockets[0][1]);
            }
            self::assertSame(['.', '..', basename($control)], scandir($directory));
            self::assertSame('keep', file_get_contents($control));
        } finally {
            self::removeRoot($root);
        }
    }

    #[Test]
    public function itLeavesAReplacementAtTheBoundSocketNameAlone(): void
    {
        if (\DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Requires a Unix socket.');
        }
        $ipc = new WorkerIpc();
        $socket = substr($ipc->hub->getUri(), \strlen('unix://'));
        self::assertSame('socket', filetype($socket));
        unlink($socket);
        file_put_contents($socket, 'replacement');
        try {
            $ipc->close();
            $ipc->close();
            self::assertFileExists($socket);
            self::assertSame('replacement', file_get_contents($socket));
        } finally {
            if (is_file($socket)) {
                unlink($socket);
                rmdir(\dirname($socket));
            }
        }
    }

    private static function shortRoot(): string
    {
        $parent = sys_get_temp_dir();
        $suffix = '/qmx-w-' . bin2hex(random_bytes(6));
        return (\strlen($parent . $suffix . '/') < 60 ? $parent : '/tmp') . $suffix;
    }

    private static function removeRoot(string $root): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRemovesStartupFilesWhenTheCoordinatorExhaustsMemory(bool $fromComposition): void
    {
        $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$registration = $hint->onExhaustion(...);
if ($argv[2] === 'composition') {
    $container = (new \Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory())->configure();
    $strategyType = \Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy::class;
    $container->getDefinition($strategyType)->setPublic(true);
    $container->compile();
    $strategy = $container->get($strategyType);
    $registration = (new \ReflectionProperty($strategy, 'registerExhaustion'))->getValue($strategy);
}
$notes = new \Qualimetrix\Infrastructure\Parallel\WorkerNotes(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream());
$factory = new \Qualimetrix\Infrastructure\Parallel\WorkerContextFactory(new \Qualimetrix\Infrastructure\Parallel\WorkerRequest(2), $notes, new \Psr\Log\NullLogger(), [PHP_BINARY], $registration);
$directory = (new \ReflectionProperty($factory, 'directory'))->getValue($factory);
file_put_contents($directory . '/start-test.log', 'startup diagnostic');
echo $directory;
$limit = (int) ceil((memory_get_usage(true) + 2 * 1024 * 1024) / (1024 * 1024));
ini_set('memory_limit', $limit . 'M');
str_repeat('x', 4 * 1024 * 1024);
PHP;
        $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', $fromComposition ? 'composition' : 'direct']);
        $process->run();
        $directory = $process->getOutput();
        try {
            self::assertSame(4, $process->getExitCode(), $process->getErrorOutput());
            self::assertStringContainsString('qmx-worker-start-', $directory);
            self::assertDirectoryDoesNotExist($directory);
        } finally {
            if (is_dir($directory)) {
                unlink($directory . '/start-test.log');
                rmdir($directory);
            }
        }
    }

    #[Test]
    public function itStartsOnlyAProcessWithMergedEnvironmentParseIniAndCapturedStreams(): void
    {
        $script = sys_get_temp_dir() . '/qmx-context-script-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($script, <<<'PHP'
<?php
return static function (): array {
    echo "payload poison\n";
    fwrite(STDERR, "QMX-WORKER-NOTE foreign untrusted\nraw line two\n");
    return [getenv('PATH'), getenv('QMX_CONTEXT_TEST_MARKER'), getenv('QMX_WORKER_NOTE_NONCE'), ini_get('short_open_tag'), ini_get('zend.multibyte'), ini_get('zend.script_encoding'), AMP_CONTEXT, getenv('PHP_INI_SCAN_DIR')];
};
PHP);
        $coordinator = <<<'PHP'
require $argv[1];
$owner = new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream();
$owner->writer(new \Symfony\Component\Console\Output\ConsoleOutput());
$notes = new \Qualimetrix\Infrastructure\Parallel\WorkerNotes($owner);
$factory = new \Qualimetrix\Infrastructure\Parallel\WorkerContextFactory(new \Qualimetrix\Infrastructure\Parallel\WorkerRequest(2), $notes, new \Psr\Log\NullLogger(), [PHP_BINARY, '-d', 'short_open_tag=0']);
$directory = (new \ReflectionProperty($factory, 'directory'))->getValue($factory);
try {
    $context = $factory->start($argv[2]);
    $result = $context->join();
} finally {
    $factory->close();
}
echo json_encode(['worker' => $result, 'expected' => [getenv('PATH'), getenv('QMX_CONTEXT_TEST_MARKER'), ini_get('short_open_tag'), ini_get('zend.multibyte'), ini_get('zend.script_encoding')], 'closed' => !is_dir($directory)], JSON_THROW_ON_ERROR);
PHP;
        $scanDirectory = getenv('PHP_INI_SCAN_DIR');
        $scanDirectory = ($scanDirectory === false ? \PHP_CONFIG_FILE_SCAN_DIR : $scanDirectory) . \PATH_SEPARATOR . '/absent-qmx-ini-scan';
        try {
            $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'short_open_tag=1', '-r', $coordinator, \dirname(__DIR__, 4) . '/vendor/autoload.php', $script], env: ['QMX_CONTEXT_TEST_MARKER' => 'carried-value', 'PHP_INI_SCAN_DIR' => $scanDirectory]);
            $process->mustRun();
            $record = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($record['expected'][0], $record['worker'][0]);
            self::assertSame('carried-value', $record['worker'][1]);
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $record['worker'][2]);
            self::assertSame('1', $record['worker'][3]);
            self::assertSame($record['expected'][3], $record['worker'][4]);
            self::assertSame($record['expected'][4], $record['worker'][5]);
            self::assertSame('process', $record['worker'][6]);
            self::assertSame($scanDirectory, $record['worker'][7]);
            self::assertTrue($record['closed']);
            $text = $process->getErrorOutput();
            self::assertStringContainsString('worker: payload poison', $text);
            self::assertStringContainsString('worker: QMX-WORKER-NOTE foreign untrusted', $text);
            self::assertStringContainsString('worker: raw line two', $text);
        } finally {
            unlink($script);
        }
    }

    #[Test]
    public function itClassifiesAnUnavailableLocalIpcDirectoryAsWorkerStartupFailure(): void
    {
        if (!file_exists('/dev/null') || is_dir('/dev/null')) {
            self::markTestSkipped('This case requires a Unix device path as an invalid temp directory.');
        }

        $coordinator = <<<'PHP'
require $argv[1];
$request = new \Qualimetrix\Infrastructure\Parallel\WorkerRequest(2, '--workers=2');
$notes = new \Qualimetrix\Infrastructure\Parallel\WorkerNotes(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream());
try {
    new \Qualimetrix\Infrastructure\Parallel\WorkerContextFactory($request, $notes, new \Psr\Log\NullLogger());
} catch (\Qualimetrix\Infrastructure\Parallel\WorkerStartFailure $failure) {
    echo $failure->getMessage();
    exit(3);
}
exit(0);
PHP;
        $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'sys_temp_dir=/dev/null', '-r', $coordinator, \dirname(__DIR__, 4) . '/vendor/autoload.php']);
        $process->run();
        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('cannot open local worker IPC', $process->getOutput());
        self::assertStringContainsString('/dev/null', $process->getOutput());
        self::assertStringContainsString('--workers=2', $process->getOutput());
        self::assertStringContainsString('--workers=0', $process->getOutput());
        self::assertSame('', $process->getErrorOutput());
    }

    #[Test]
    public function itDoesNotInheritTheCoordinatorsHeldTargetDescriptor(): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('Kernel descriptor inspection requires /proc/self/fd.');
        }
        $directory = sys_get_temp_dir() . '/qmx-context-held-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $target = $directory . '/held-report.json';
        $held = \Qualimetrix\Core\FileTarget\Publication\HeldTarget::claim(\Qualimetrix\Core\FileTarget\Resolution\TargetPath::resolve($target));
        $script = $directory . '/inspect.php';
        file_put_contents($script, <<<'PHP'
<?php
return static function (): array {
    $paths = glob('/proc/self/fd/*');
    $result = [];
    foreach ($paths === false ? [] : $paths as $path) {
        $name = @readlink($path);
        if ($name !== false) $result[] = $name;
    }
    return $result;
};
PHP);
        $notes = new WorkerNotes(new ErrorStream());
        $factory = new WorkerContextFactory(new WorkerRequest(2), $notes, new \Psr\Log\NullLogger());
        try {
            $context = $factory->start($script);
            $descriptors = $context->join();
            self::assertNotEmpty($descriptors);
            self::assertNotContains($target, $descriptors);
        } finally {
            $factory->close();
            $held->release();
            unlink($script);
            if (is_file($target)) {
                unlink($target);
            }
            rmdir($directory);
        }
    }

}
