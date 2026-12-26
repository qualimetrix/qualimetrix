<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Manual;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Manual\ManualPointer;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;

/** Every pointer comes from a real refusal: an authored spelling decides what the position holds. */
#[CoversClass(ManualPointer::class)]
final class ManualPointerTest extends TestCase
{
    private const string FRONT_PAGE = 'qmx man';

    private static ?Application $application = null;

    private string $directory;
    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->directory = sys_get_temp_dir() . '/qmx-pointer-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o700, true);
        file_put_contents($this->directory . '/src/A.php', "<?php\nfinal class A {}\n");
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        (new Filesystem())->remove($this->directory);
    }

    public static function tearDownAfterClass(): void
    {
        self::$application = null;
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('provideRefusals')]
    public function itNamesTheEntryThatExplainsTheRefusal(string $yaml, array $arguments, string $expected): void
    {
        file_put_contents('qmx.yaml', $yaml);
        file_put_contents('broken-baseline.json', '{"version": 15, "nonsense": 1}');
        file_put_contents('own-preset.yaml', "fail_on: warnin\n");

        [$stderr] = self::ask($arguments);
        self::assertStringEndsWith(
            $expected === self::FRONT_PAGE ? "Manual: qmx man · https://qualimetrix.dev\n" : \sprintf("Manual: %s\n", $expected),
            $stderr,
        );

        [, $stdout] = self::ask($arguments + ['--format' => 'json']);
        self::assertSame($expected, json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR)['manual'], $stdout);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function provideRefusals(): iterable
    {
        $check = ['command' => 'check', '--no-snapshot' => true];

        yield 'an unknown root key' => ["nonsense: 1\n", $check, 'qmx man config'];
        yield 'a retired root key' => ["exclude_paths: [src]\n", $check, 'qmx man config'];
        yield 'a value of a root key' => ["fail_on: warnin\n", $check, 'qmx man config fail_on'];
        yield 'a value of a root key in another spelling' => ["failOn: warnin\n", $check, 'qmx man config failOn'];
        yield 'an unknown rule' => ["rules: {complexity.cnn: {warning: 1}}\n", $check, 'qmx man rule'];
        yield 'an unknown option of a rule' => ["rules: {complexity.ccn: {method: {warnin: 1}}}\n", $check, 'qmx man rule complexity.ccn'];
        yield 'an unknown key of the architecture' => ["architecture: {alow: {}}\n", $check, 'qmx man config architecture'];
        yield 'a value of an architecture key' => ["architecture: {coverage: wran}\n", $check, 'qmx man config architecture.coverage'];
        yield 'an element of an architecture key' => ["architecture: {layers: [{name: a, patterns: ['A'], nonsense: 1}]}\n", $check, 'qmx man config architecture.layers'];
        yield 'an unknown preset' => ["paths: [src]\n", $check + ['--preset' => ['nonsense']], 'qmx man guide presets'];
        yield 'a key inside a preset' => ["paths: [src]\n", $check + ['--preset' => ['./own-preset.yaml']], 'qmx man config fail_on'];
        yield 'a damaged baseline' => ["paths: [src]\n", $check + ['--baseline' => 'broken-baseline.json'], 'qmx man guide baseline'];
        yield 'an option of a command' => ["paths: [src]\n", $check + ['--workers' => 'x'], 'qmx man command check'];
        yield 'an unknown option' => ["paths: [src]\n", ['command' => 'check', '--nonsense' => true], 'qmx man command check'];
        yield 'a rule option of the command line' => ["paths: [src]\n", $check + ['--rule-opt' => ['complexity.ccn:warnin=1']], 'qmx man command check'];
        yield 'a retired rule option of the command line' => ["paths: [src]\n", $check + ['--rule-opt' => ['coupling.cbo:exclude_paths=x']], 'qmx man command check'];
        yield 'a key that an option of the command line requires' => ["paths: [src]\n", $check + ['--rule-opt' => ['architecture.unassigned-class:mode=error']], 'qmx man config architecture.layers'];
        yield 'an unknown command' => ["paths: [src]\n", ['command' => 'nonsense'], self::FRONT_PAGE];
    }

    /** The code is defined by the project, so no registry names it; the report is what a reader follows. */
    #[Test]
    #[TestWith(['summary'])]
    #[TestWith(['text'])]
    public function itExplainsAMetricOfTheProjectFromAReport(string $format): void
    {
        file_put_contents('qmx.yaml', "paths: [src]\nonly_rules: [computed.code-density]\ncomputed_metrics:\n  computed.code-density: {formula: '99', levels: [project], error: 90}\n");

        $tester = new ApplicationTester(self::application());
        $tester->run(['command' => 'check', '--no-snapshot' => true, '--format' => $format]);
        self::assertSame(1, substr_count($tester->getDisplay(), "Explain a rule: qmx man rule computed.code-density\n"), $tester->getDisplay());

        $tester->run(['command' => 'man', 'words' => ['rule', 'computed.code-density']]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    #[Test]
    public function itSendsAMissOfTheManualToItsFrontPage(): void
    {
        [$stderr] = self::ask(['command' => 'man', 'words' => ['zzqqxx']]);

        self::assertStringEndsWith("Manual: qmx man · https://qualimetrix.dev\n", $stderr);
    }

    #[Test]
    public function itSendsAFrameworkCommandToTheFrontPage(): void
    {
        self::ask(['command' => 'check', '--workers' => 'x']);
        [$stderr] = self::ask(['command' => 'list', '--nonsense' => true]);

        self::assertStringEndsWith("Manual: qmx man · https://qualimetrix.dev\n", $stderr, 'The command of the previous run is forgotten.');
    }

    #[Test]
    public function itForgetsTheCommandBeforeARefusalOfTheApplication(): void
    {
        self::ask(['command' => 'check', '--workers' => 'x']);
        [$stderr] = self::ask(['command' => 'check', '--working-dir' => '/nonexistent']);

        self::assertStringEndsWith("Manual: qmx man · https://qualimetrix.dev\n", $stderr);
    }

    #[Test]
    public function itPrintsEachPointerOnceAndGivesEveryErrorItsOwn(): void
    {
        file_put_contents('qmx.yaml', "exclude_paths: [src]\nexclude_namespaces: [A]\nformat: text-verbose\n");
        $check = ['command' => 'check', '--no-snapshot' => true];

        [$stderr] = self::ask($check);
        self::assertStringEndsWith("fixed.\nManual: qmx man config\nManual: qmx man config format\n", $stderr);

        [, $stdout] = self::ask($check + ['--format' => 'json']);
        $envelope = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(
            ['qmx man config', 'qmx man config', 'qmx man config format'],
            [$envelope['manual'], ...array_column($envelope['further_errors'], 'manual')],
        );
    }

    #[Test]
    public function itReturnsToTheOuterCommandAfterANestedInvocation(): void
    {
        // Through the production wiring: its memory hint opens an invocation of its own.
        $application = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
        $application->setAutoExit(false);
        $application->addCommand((new Command('rules'))->setCode(static fn(): int => throw new InvalidArgumentException('inner')));
        $application->addCommand((new Command('check'))->setCode(static function (InputInterface $input, OutputInterface $output) use ($application): int {
            $application->doRun(new ArrayInput(['command' => 'rules']), $output);

            throw new InvalidArgumentException('outer');
        }));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'check'], ['capture_stderr_separately' => true]);

        self::assertSame(
            "Configuration error: inner\nManual: qmx man command rules\nConfiguration error: outer\nManual: qmx man command check\n",
            $tester->getErrorOutput(),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{string, string} standard error, then standard output
     */
    private static function ask(array $arguments): array
    {
        $tester = new ApplicationTester(self::application());
        $tester->run($arguments, ['capture_stderr_separately' => true]);
        self::assertSame(3, $tester->getStatusCode(), $tester->getErrorOutput() . $tester->getDisplay());

        return [$tester->getErrorOutput(), $tester->getDisplay()];
    }

    private static function application(): Application
    {
        if (self::$application === null) {
            self::$application = Application::forProduct(
                static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
                OutOfMemoryHint::register(),
            );
            self::$application->setAutoExit(false);
        }

        return self::$application ?? throw new RuntimeException('No application.');
    }
}
