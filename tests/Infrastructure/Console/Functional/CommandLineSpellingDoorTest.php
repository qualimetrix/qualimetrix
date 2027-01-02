<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Baseline\ChannelRename\BaselineRenameChannelsCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RuleListing\RulesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotBatchCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotMetricsRankCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotMetricsShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\CommandLoader\ContainerCommandLoader;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Every door that reads a valued option or argument, fed by an embedder's
 * array input a value no command line can spell.
 *
 * Argv delivers strings only, so each of these doors was written for a
 * string, and a boolean reached it as a type error reported as the product's
 * own failure (exit 1), or was dropped and the run went on without the input
 * it was given (exit 2). Either way the caller learned nothing about their
 * input.
 */
#[CoversClass(CommandLineSpelling::class)]
final class CommandLineSpellingDoorTest extends TestCase
{
    private static ?ContainerBuilder $container = null;

    public static function tearDownAfterClass(): void
    {
        self::$container = null;
    }

    private static function container(): ContainerBuilder
    {
        $container = self::$container ??= (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        if (!$manifest instanceof ManifestSnapshotControlInterface) {
            throw new LogicException('The command fixture has no manifest snapshot lifetime owner.');
        }
        $manifest->beginInvocation();

        return $container;
    }
    private string $fixture = '';

    private string $workingDirectory = '';

    protected function setUp(): void
    {
        $workingDirectory = getcwd();
        self::assertNotFalse($workingDirectory);
        $this->workingDirectory = $workingDirectory;

        $this->fixture = sys_get_temp_dir() . '/qmx-spelling-door-' . bin2hex(random_bytes(6));
        mkdir($this->fixture . '/src', 0o755, true);
        file_put_contents($this->fixture . '/src/A.php', "<?php\nnamespace App;\nfinal class A {}\n");
        file_put_contents($this->fixture . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        chdir($this->fixture);
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        self::remove($this->fixture);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function provideDoors(): iterable
    {
        $check = ['command' => 'check', 'paths' => ['src'], '--no-cache' => true, '--workers' => '0'];

        foreach (['output', 'config', 'baseline', 'log-file', 'log-level', 'report', 'format', 'cache-dir', 'fail-on', 'memory-limit', 'profile-format', 'group-by', 'namespace', 'class', 'top'] as $option) {
            yield 'check --' . $option => [[...$check, '--' . $option => true], '--' . $option];
        }
        foreach (['suppress-path', 'suppress-namespace', 'rule-opt', 'preset', 'exclude', 'disable-rule', 'only-rule', 'exclude-health', 'format-opt'] as $option) {
            yield 'check --' . $option => [[...$check, '--' . $option => [true]], '--' . $option];
        }
        yield 'check --rule-opt false' => [[...$check, '--rule-opt' => [false]], '--rule-opt'];
        yield 'check --workers' => [['command' => 'check', 'paths' => ['src'], '--no-cache' => true, '--workers' => true], '--workers'];
        yield 'check paths' => [['command' => 'check', 'paths' => [true], '--no-cache' => true, '--workers' => '0'], 'paths'];

        $graph = ['command' => 'snapshot:export', '--path' => ['src'], '--format' => 'dot'];
        foreach (['format', 'direction', 'output'] as $option) {
            yield 'snapshot:export --' . $option => [[...$graph, '--' . $option => true], '--' . $option];
        }
        foreach (['namespace', 'exclude-namespace'] as $option) {
            yield 'snapshot:export --' . $option => [[...$graph, '--' . $option => [true]], '--' . $option];
        }
        yield 'snapshot:export --path' => [[...$graph, '--path' => [true]], '--path'];

        yield 'rules --group' => [['command' => 'rules', '--group' => true], '--group'];
        yield 'directives --format' => [['command' => 'directives', 'paths' => ['src'], '--format' => true], '--format'];
        yield 'directives --sweep' => [['command' => 'directives', 'paths' => ['src'], '--sweep' => true], '--sweep'];
        foreach (['cache-dir', 'workers', 'memory-limit'] as $option) {
            yield 'directives --' . $option => [['command' => 'directives', 'paths' => ['src'], '--' . $option => true], '--' . $option];
        }
        yield 'snapshot:views:assignment --format' => [['command' => 'snapshot:views:assignment', 'class' => 'App\A', '--format' => true], '--format'];
        yield 'snapshot:views:assignment class' => [['command' => 'snapshot:views:assignment', 'class' => true], 'class'];
        yield 'snapshot:metrics:show subject' => [['command' => 'snapshot:metrics:show', 'subject' => true, '--snapshot' => 'id'], 'subject'];
        yield 'snapshot:batch id' => [['command' => 'snapshot:batch', 'id' => true, '--ask' => ['["show"]']], 'id'];
        yield 'snapshot:batch --ask' => [['command' => 'snapshot:batch', 'id' => 'id', '--ask' => [true]], '--ask'];
        $rank = ['command' => 'snapshot:metrics:rank', 'metric' => 'complexity.wmc', '--level' => 'class', '--snapshot' => 'id'];
        foreach (['metric', '--snapshot', '--level', '--min', '--consumers', '--marked'] as $door) {
            yield 'snapshot:metrics:rank ' . $door => [[...$rank, $door => true], $door];
        }

        yield 'baseline:generate baseline' => [['command' => 'baseline:generate', 'baseline' => true, 'paths' => ['src']], 'baseline'];
        yield 'baseline:generate --mode' => [['command' => 'baseline:generate', 'baseline' => 'b.json', 'paths' => ['src'], '--mode' => true], '--mode'];
        yield 'baseline:update baseline' => [['command' => 'baseline:update', 'baseline' => true, 'paths' => ['src']], 'baseline'];
        yield 'baseline:cleanup baseline' => [['command' => 'baseline:cleanup', 'baseline' => true, 'paths' => ['src']], 'baseline'];
        yield 'baseline:cleanup --remove' => [['command' => 'baseline:cleanup', 'baseline' => 'b.json', 'paths' => ['src'], '--remove' => [true]], '--remove'];
        yield 'baseline:explain subject' => [['command' => 'baseline:explain', 'subject' => true, 'paths' => ['src']], 'subject'];
        yield 'baseline:explain --format' => [['command' => 'baseline:explain', 'subject' => 'App\A', 'paths' => ['src'], '--format' => true], '--format'];
        yield 'baseline:explain --channel' => [['command' => 'baseline:explain', 'subject' => 'App\A', 'paths' => ['src'], '--channel' => true], '--channel'];
        yield 'baseline:explain --baseline' => [['command' => 'baseline:explain', 'subject' => 'App\A', 'paths' => ['src'], '--baseline' => true], '--baseline'];
        yield 'baseline:rename-channels baseline' => [['command' => 'baseline:rename-channels', 'baseline' => true, 'map' => 'm.tsv'], 'baseline'];
        yield 'baseline:rename-channels map' => [['command' => 'baseline:rename-channels', 'baseline' => 'b.json', 'map' => true], 'map'];
        yield 'baseline:rename-channels --format' => [['command' => 'baseline:rename-channels', 'baseline' => 'b.json', 'map' => 'm.tsv', '--format' => true], '--format'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[Test]
    #[DataProvider('provideDoors')]
    public function itRefusesAValueNoCommandLineCanSpell(array $input, string $door): void
    {
        $tester = $this->application();
        $exit = $tester->run($input, ['capture_stderr_separately' => true]);
        $said = $tester->getErrorOutput() . $tester->getDisplay();

        self::assertSame(3, $exit, $said);
        self::assertStringContainsString(\sprintf('Invalid %s value of type bool', $door), $said);
    }

    /**
     * `--report` is single-valued, and its reader took any non-string as "not
     * written": a list or a number ran the whole project unscoped, exit 0.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideReportValues(): iterable
    {
        yield 'a list' => [['git:HEAD'], 'Invalid --report value of type array'];
        yield 'a number, read as its digits' => [5, 'Invalid report scope: 5'];
    }

    #[Test]
    #[DataProvider('provideReportValues')]
    public function itRefusesAReportScopeNoCommandLineSpells(mixed $report, string $refusal): void
    {
        $tester = $this->application();
        $exit = $tester->run(
            ['command' => 'check', 'paths' => ['src'], '--no-cache' => true, '--workers' => '0', '--report' => $report],
            ['capture_stderr_separately' => true],
        );
        $said = $tester->getErrorOutput() . $tester->getDisplay();

        self::assertSame(3, $exit, $said);
        self::assertStringContainsString($refusal, $said);
    }

    /**
     * The legitimate neighbour: an integer is the number a command line would
     * have typed, and a value-optional flag written through an array input as
     * `true` is the flag alone.
     */
    #[Test]
    public function itReadsAnIntegerAsItsDigitsAndAFlagWrittenAsTrueAsTheFlag(): void
    {
        $tester = $this->application();
        $exit = $tester->run(
            ['command' => 'check', 'paths' => ['src'], '--no-cache' => true, '--workers' => 0, '--format' => 'json', '--top' => 5, '--profile' => true],
            ['capture_stderr_separately' => true],
        );

        self::assertNotContains($exit, [1, 3], $tester->getErrorOutput());
        /** @var array<string, mixed> $report */
        $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('error', $report);
        self::assertFileDoesNotExist($this->fixture . '/1', 'A value-optional flag written as true names no file.');
    }

    private function application(): ApplicationTester
    {
        $container = self::container();
        /** @var ErrorStream $errorStream */
        $errorStream = $container->get(ErrorStream::class);
        /** @var RefusalPresenter $refusalPresenter */
        $refusalPresenter = $container->get(RefusalPresenter::class);
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $application = new Application($errorStream, $refusalPresenter, static fn(): ManifestSnapshotControlInterface => $manifest);
        $application->setAutoExit(false);
        $application->setCommandLoader(new ContainerCommandLoader($container, [
            'check' => CheckCommand::class,
            'baseline:generate' => BaselineGenerateCommand::class,
            'baseline:update' => BaselineUpdateCommand::class,
            'baseline:cleanup' => BaselineCleanupCommand::class,
            'baseline:explain' => BaselineExplainCommand::class,
            'baseline:rename-channels' => BaselineRenameChannelsCommand::class,
            'snapshot:views:assignment' => SnapshotAssignmentCommand::class,
            'snapshot:batch' => SnapshotBatchCommand::class,
            'snapshot:metrics:show' => SnapshotMetricsShowCommand::class,
            'snapshot:metrics:rank' => SnapshotMetricsRankCommand::class,
            'directives' => DirectivesCommand::class,
            'snapshot:export' => SnapshotExportCommand::class,
            'rules' => RulesCommand::class,
        ]));

        return new ApplicationTester($application);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }

        if (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
