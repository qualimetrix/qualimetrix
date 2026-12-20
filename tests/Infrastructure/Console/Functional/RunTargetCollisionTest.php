<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Console\Tester\CommandTester;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RunTargets::class)]
final class RunTargetCollisionTest extends TestCase
{
    private string $directory;
    private string $originalCwd;

    protected function setUp(): void
    {
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $this->originalCwd = $cwd;
        $this->directory = sys_get_temp_dir() . '/qmx-collision-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/Source.php', '<?php namespace Demo; final class Source {}');
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        foreach (array_diff((array) scandir($this->directory), ['.', '..']) as $entry) {
            unlink($this->directory . '/' . $entry);
        }
        rmdir($this->directory);
    }

    #[Test]
    public function itRefusesAReportAndProfileNamingOneExistingInodeBeforeEitherWrites(): void
    {
        $report = $this->directory . '/report.json';
        file_put_contents($report, 'KEEP');
        link($report, $this->directory . '/profile.json');

        $tester = $this->check(['--output' => $report, '--profile' => $this->directory . '/profile.json']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('same output target', $tester->getDisplay());
        self::assertSame('KEEP', file_get_contents($report));
        self::assertSame('KEEP', file_get_contents($this->directory . '/profile.json'));
    }

    #[Test]
    public function itRefusesAnImplicitReportAndProfileNamingStandardOutput(): void
    {
        $tester = $this->check(['--profile' => 'php://stdout']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('standard output', $tester->getDisplay());
        self::assertSame(['Source.php'], array_values(array_diff((array) scandir($this->directory), ['.', '..'])));
    }

    #[Test]
    public function itRefusesAReportAndLogNamingOneAbsentPathWithoutCreatingIt(): void
    {
        $path = $this->directory . '/both.json';
        $tester = $this->check(['--output' => $path, '--log-file' => $path]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('same output target', $tester->getDisplay());
        self::assertFileDoesNotExist($path);
    }

    #[Test]
    public function itRefusesAReportThatNamesItsExplicitConfigurationInput(): void
    {
        $config = $this->directory . '/qmx.yaml';
        $original = "rules: {}\n";
        file_put_contents($config, $original);

        $tester = $this->check(['--config' => $config, '--output' => $config]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('same input target', $tester->getDisplay() . $tester->getErrorOutput());
        self::assertSame($original, file_get_contents($config));
    }

    #[Test]
    public function itRefusesAReportThatNamesItsBaselineInput(): void
    {
        $baseline = $this->directory . '/baseline.json';
        $original = '{"version":14,"generated":"2026-08-05T12:00:00+03:00","scope":[],"exclusions":{"patterns":[],"generated":"excluded"},"entries":{}}';
        file_put_contents($baseline, $original);

        $tester = $this->check(['--baseline' => $baseline, '--output' => $baseline]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('same input target', $tester->getDisplay() . $tester->getErrorOutput());
        self::assertSame($original, file_get_contents($baseline));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function baselineAliases(): iterable
    {
        yield 'explicit stdout' => ['--output', 'php://stdout', '>>baseline.json'];
        yield 'stderr profile' => ['--profile', '/dev/fd/2', '2>>alias.json'];
        yield 'third descriptor log' => ['--log-file', 'php://fd/3', '3>>alias.json'];
    }

    #[Test]
    #[DataProvider('baselineAliases')]
    public function itProtectsBaselineIdentitiesAcrossRuntimeSetupAndClaim(string $option, string $target, string $redirect): void
    {
        $original = '{"version":15,"generated":"2026-08-05T12:00:00+03:00","scope":["Source.php"],"exclusions":{"patterns":[],"generated":"excluded"},"entries":{}}';
        file_put_contents('baseline.json', $original);
        link('baseline.json', 'alias.json');
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" ' . $redirect, 'sh', \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx',
            'check', 'Source.php', '--format=json', '--workers=0', '--no-cache', '-vv',
            '--baseline=baseline.json', $option . '=' . $target,
        ], $this->directory);

        self::assertSame($original, file_get_contents('baseline.json'));
        self::assertSame(3, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('--baseline name the same input target', $run['stdout'] . $run['stderr']);
    }

    #[Test]
    public function itAcceptsOnlyTheReportOnAnExplicitErrorDescriptor(): void
    {
        $run = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', 'Source.php', '--format=json',
            '--workers=0', '--no-cache', '-vv', '--output=php://stderr',
        ], $this->directory);

        self::assertSame(0, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertSame('', $run['stdout']);
        self::assertArrayHasKey('summary', json_decode($run['stderr'], true, flags: \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function inputDescriptors(): iterable
    {
        yield 'stdin' => [0, false];
        yield 'additional descriptor' => [3, false];
        yield 'redirected stdout' => [1, true];
        yield 'redirected stderr' => [2, true];
        yield 'redirected additional descriptor' => [3, true];
    }

    #[Test]
    #[DataProvider('inputDescriptors')]
    public function itRetainsDescriptorInputsUntilLateLogJudgement(int $descriptor, bool $redirect): void
    {
        $script = <<<'PHP'
require $argv[1];
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(
    new \Qualimetrix\Infrastructure\Logging\LoggerFactory(),
    \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register(),
);
$fd = (int) $argv[2];
if ($argv[3] === 'redirect') {
    $previous = match ($fd) {
        1 => STDOUT,
        2 => STDERR,
        3 => fopen('Source.php', 'r'),
    };
    if ($fd === 3) {
        // PHP startup can already own fd 3. Locate the descriptor we can close.
        $source = \Qualimetrix\Core\FileTarget\FileIdentity::fromStat(fstat($previous));
        while ($fd < 64 && \Qualimetrix\Infrastructure\Console\Publication\ProcessStreams::identity($fd)?->sameAs($source) !== true) {
            ++$fd;
        }
        if ($fd === 64) {
            exit(7);
        }
    }
}
$targets->assertSeparateFromInputs(['--baseline' => 'php://fd/' . $fd]);
$targets->judge('--log-file', 'alias.json');
if (isset($previous)) {
    // The next open reuses the lowest available descriptor.
    fclose($previous);
    $baseline = fopen('baseline.json', 'r');
    $actual = \Qualimetrix\Infrastructure\Console\Publication\ProcessStreams::identity($fd);
    if ($actual?->sameAs(\Qualimetrix\Core\FileTarget\FileIdentity::fromStat(fstat($baseline))) !== true) {
        exit(6);
    }
}
try {
    $targets->claim(static fn(): null => null);
} catch (\Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal $failure) {
    fwrite($fd === 2 ? STDOUT : STDERR, $failure->getMessage());
    exit(3);
}
PHP;
        file_put_contents('baseline.json', 'keep');
        link('baseline.json', 'alias.json');
        $setup = $redirect ? '3<&-' : $descriptor . '<baseline.json';
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" ' . $setup, 'sh',
            \PHP_BINARY, '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', (string) $descriptor,
            $redirect ? 'redirect' : 'keep',
        ], $this->directory);

        self::assertSame(3, $run['exitCode'], $run['stderr']);
        self::assertStringContainsString('--log-file and --baseline name the same input target', $run['stdout'] . $run['stderr']);
        self::assertSame('keep', file_get_contents('baseline.json'));
    }

    #[Test]
    public function itAllowsTheSameNullDeviceForTwoExplicitDocuments(): void
    {
        $tester = $this->check(['--output' => '/dev/null', '--profile' => '/dev/null']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertSame('char', filetype('/dev/null'));
    }

    #[Test]
    #[DataProvider('stderrOutputs')]
    public function itAllowsAnExplicitStderrReportWhenShellRedirectsStderrToStdout(string $option): void
    {
        $command = escapeshellarg(\PHP_BINARY)
            . ' ' . escapeshellarg(\dirname(__DIR__, 4) . '/bin/qmx')
            . ' check Source.php --format=json --workers=0 --no-cache ' . $option . '=/dev/stderr 2>&1';
        $run = ChildProcess::run(['sh', '-c', $command], $this->directory);

        self::assertSame(0, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('"summary"', $run['stdout']);
        self::assertStringNotContainsString('same output target', $run['stdout']);
    }

    /** @return iterable<string, array{string}> */
    public static function stderrOutputs(): iterable
    {
        foreach (['--output', '--log-file', '--profile'] as $option) {
            yield $option => [$option];
        }
    }

    /** @param array<string, mixed> $options */
    private function check(array $options): CommandTester
    {
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->directory . '/Source.php'],
            '--format' => 'json',
            '--workers' => '0',
            '--no-cache' => true,
            ...$options,
        ], ['capture_stderr_separately' => true]);

        return $tester;
    }
}
