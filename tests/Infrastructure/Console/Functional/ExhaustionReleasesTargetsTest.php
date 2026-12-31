<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetClaimLifecycle;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RunTargetClaimLifecycle::class)]
final class ExhaustionReleasesTargetsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, int}> */
    public static function publicationFailures(): iterable
    {
        yield 'stdout exhaustion' => ['stdout', 'prefix', '', 4];
        yield 'held stdout exhaustion' => ['held', 'prefix', '', 4];
        yield 'profile exhaustion' => ['partial-profile', 'prefix', '', 4];
        yield 'regular precommit exhaustion' => ['pending', 'envelope', '', 4];
        yield 'regular postcommit exhaustion' => ['committed', '', '', 4];
        yield 'stdout profile then failed report' => ['profile', 'profile', '', 5];
        yield 'stdout log then failed report' => ['log', 'log', '', 5];
        yield 'independent profile then failed report' => ['independent', 'envelope', '', 5];
        yield 'stderr report' => ['stderr', '', 'prefix', 5];
        yield 'merged descriptors' => ['merged', 'prefix', '', 5];
        yield 'held stdout second chunk' => ['failed', 'prefix', '', 5];
    }

    #[Test]
    #[DataProvider('publicationFailures')]
    public function itJudgesTheAnswerBeforeReleasingTargets(string $case, string $stdout, string $stderr, int $status): void
    {
        $directory = sys_get_temp_dir() . '/qmx-stream-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o700);
        $report = $directory . '/report';
        file_put_contents($report, 'old');
        $script = <<<'PHP'
require $argv[1];
$case = $argv[2];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$hint->answerThrough(new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream()), $output, 'json');
$logger = new \Qualimetrix\Infrastructure\Logging\LoggerFactory();
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets($logger, $hint);
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession(
    $targets,
    new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream()),
);
$exhaust = static function (): never {
    ini_set('memory_limit', (string) (memory_get_usage(true) + 2 * 1024 * 1024));
    str_repeat('x', 8 * 1024 * 1024);
    throw new LogicException('memory limit not applied');
};
exit($session->run($output, 'json', static function () use ($targets, $case, $output, $logger, $exhaust): never {
    if ($case === 'stdout') {
        $targets->reportOnStandardOutput();
    } else {
        $targets->judge('--output', match ($case) {
            'held', 'merged', 'failed' => 'php://stdout',
            'stderr' => 'php://stderr',
            default => 'report',
        });
    }
    if ($case === 'log') {
        $targets->judge('--log-file', 'php://stdout');
        $logger->create(new \Symfony\Component\Console\Output\NullOutput(), 'php://stdout', null)->info('early log');
    }
    if (in_array($case, ['profile', 'independent', 'partial-profile'], true)) {
        $targets->judge('--profile', $case === 'independent' ? 'profile' : 'php://stdout');
    }
    $targets->claim(static fn(): null => null);
    if (in_array($case, ['profile', 'independent'], true)) {
        $targets->write('--profile', 'profile');
    }
    if ($case === 'committed') {
        $targets->write('--output', 'done');
        $exhaust();
    }
    $chunks = static function () use ($case, $exhaust): iterable {
        yield 'prefix';
        if (in_array($case, ['pending', 'stdout', 'held', 'partial-profile'], true)) {
            $exhaust();
        }
        throw new LogicException('producer stopped');
    };
    if ($case === 'stdout') {
        $targets->writeStandardOutput($output, $chunks());
    } else {
        $targets->writeChunks($case === 'partial-profile' ? '--profile' : '--output', $chunks());
    }
    throw new LogicException('unexpected success');
}));
PHP;
        try {
            $command = [\PHP_BINARY, '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', $case];
            $run = ChildProcess::run($case === 'merged' ? ['/bin/sh', '-c', 'exec "$@" 2>&1', 'sh', ...$command] : $command, $directory);
            self::assertSame($status, $run['exitCode'], $run['stdout'] . $run['stderr']);
            if ($stdout === 'envelope') {
                self::assertSame($status, json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
                self::assertSame('', $run['stderr']);
            } else {
                if ($stdout === 'log') {
                    self::assertSame('early log', json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR)['message']);
                } else {
                    self::assertSame($stdout, $run['stdout']);
                }
                if (\in_array($case, ['stderr', 'merged'], true)) {
                    self::assertSame($stderr, $run['stderr']);
                } else {
                    self::assertStringContainsString($status === 4 ? 'ran out of memory' : 'producer stopped', $run['stderr']);
                }
            }
            self::assertSame($case === 'committed' ? 'done' : 'old', file_get_contents($report));
            if ($case === 'independent') {
                self::assertSame('profile', file_get_contents($directory . '/profile'));
                unlink($directory . '/profile');
            }
            self::assertSame(['report'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
        } finally {
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itReleasesUnpublishedReportAndProfileTargetsWhenTheCoordinatorRunsOutOfMemory(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-oom-targets-' . bin2hex(random_bytes(6));
        $project = sys_get_temp_dir() . '/qmx-oom-project-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        self::assertTrue(mkdir($project . '/src', 0777, true));
        self::assertNotFalse(file_put_contents($project . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}'));
        self::assertNotFalse(file_put_contents($project . '/src/Source.php', '<?php namespace Fixture; final class Source {}'));
        $report = $directory . '/report.json';
        $profile = $directory . '/profile.json';
        self::assertSame(3, file_put_contents($report, 'OLD'));

        try {
            $run = ChildProcess::run([
                \PHP_BINARY,
                '-r',
                self::applicationWithExhaustedPipeline(),
                'check',
                'src',
                '--workers=0',
                '--no-cache',
                '--no-progress',
                '--memory-limit=64M',
                '--format=json',
                '--output=' . $report,
                '--profile=' . $profile,
            ], $project);

            self::assertSame(4, $run['exitCode'], $run['stdout'] . $run['stderr']);
            /** @var array{error: string, exit_code: int} $answer */
            $answer = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(4, $answer['exit_code']);
            self::assertStringContainsString('ran out of memory', $answer['error']);
            self::assertStringContainsString('memory_limit=64M, source=option --memory-limit', $answer['error']);
            self::assertSame('', $run['stderr']);
            self::assertSame('OLD', file_get_contents($report));
            self::assertFileDoesNotExist($profile);
            self::assertSame(['report.json'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
        } finally {
            if (is_file($report)) {
                unlink($report);
            }
            if (is_file($profile)) {
                unlink($profile);
            }
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
            unlink($project . '/composer.json');
            unlink($project . '/src/Source.php');
            rmdir($project . '/src');
            rmdir($project);
        }
    }

    private static function applicationWithExhaustedPipeline(): string
    {
        return str_replace(
            '__AUTOLOAD__',
            var_export(\dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            <<<'PHP'
require __AUTOLOAD__;

$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
exit(\Qualimetrix\Infrastructure\Console\Application\Application::forProduct(
    static function (\Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics $diagnostics): \Symfony\Component\DependencyInjection\ContainerBuilder {
        $container = (new \Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory())->configure($diagnostics);
        $container->set('test.exhausted', new class implements \Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface {
            public function analyze(\Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration $configuration, \Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement $requirement = \Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement::Required, ?\Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest $movement = null, ?string $explainSubject = null): \Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult
            {
                str_repeat('x', 256 * 1024 * 1024);
            }
        });
        $container->getDefinition(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class)
            ->setArgument('$analyzer', new \Symfony\Component\DependencyInjection\Reference('test.exhausted'));
        $container->compile();

        return $container;
    },
    $hint,
)->run());
PHP,
        );
    }
}
