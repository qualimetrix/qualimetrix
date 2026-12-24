<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummaryBuilder;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthMetricCatalog;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Evidence\Prioritization\Impact\ClassRankResolver;
use Qualimetrix\Analysis\Evidence\Prioritization\Impact\ImpactCalculator;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Inline\Contract\DirectiveObservations;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\CheckReport\Assembly\ReportAssembler;
use Qualimetrix\Infrastructure\Console\CheckReport\FormatBinding\FormatterContextFactory;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitCodeResolver;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitPolicy;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Qualimetrix\Infrastructure\Git\GitScope;
use Qualimetrix\Infrastructure\Logging\LoggerFactory;
use Qualimetrix\Infrastructure\Profiler\ProfileSession;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\FormatterRegistryInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\OutputFormat;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Contract\Report\ReportProjectScope;
use Qualimetrix\Reporting\DrillDown\FindingFilter;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionResult;
use Qualimetrix\Reporting\Health\SummaryEnricher;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ReportAssembler::class)]
#[CoversClass(\Qualimetrix\Infrastructure\Console\CheckReport\FormatBinding\ReportFormatter::class)]
#[CoversClass(\Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\ReportPublication::class)]
#[CoversClass(OutputHelper::class)]
final class ReportAssemblerTest extends TestCase
{
    #[Test]
    public function itMergesIndependentRunAndFilterPopulationsWithoutDoubleAdoption(): void
    {
        $trace = new \Qualimetrix\Analysis\Finding\Population\PopulationTrace();
        $trace->record(
            'complexity.ccn',
            new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('complexity.ccn'),
            \Qualimetrix\Core\Symbol\SymbolLevel::Callable,
            \Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity::occurrence('missing', 0, 'callable'),
            'callable-value',
            'Callable complexity was not published.',
        );
        $population = $trace->freeze();
        $summary = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary([
            new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricValueAbsence(
                'computed.custom',
                \Qualimetrix\Core\Symbol\SymbolLevel::Project,
                noValueCount: 1,
            ),
        ]);
        $otherTrace = new \Qualimetrix\Analysis\Finding\Population\PopulationTrace();
        $otherTrace->record(
            'complexity.ccn',
            new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('complexity.ccn'),
            \Qualimetrix\Core\Symbol\SymbolLevel::Callable,
            \Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity::occurrence('missing', 0, 'callable'),
            'callable-value',
            'Callable complexity was not published.',
        );
        $filtered = new \Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionResult(
            [],
            new \Qualimetrix\Analysis\Policy\Inline\Contract\AnnotationSuppressionResult([], [], []),
            population: $population->merge($otherTrace->freeze()),
        );
        $result = AnalysisResult::fromRun(
            $this->analysisResult()->measured,
            new DirectiveObservations([], []),
            null,
            [],
            computedMetricEvaluation: $summary,
            population: $population,
        );
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->expects(self::once())->method('format')->with(
            self::callback(static function (Report $report) use ($summary): bool {
                self::assertSame($summary, $report->computedMetricEvaluation);
                self::assertSame(2, $report->population->abstentions()[0]->count);
                self::assertStringContainsString('Rule population incomplete', implode(' ', \Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator::lines($report)));
                self::assertSame(['["missing",0]'], $report->population->abstentions()[0]->examples);
                self::assertSame([], $report->findings);
                return true;
            }),
            self::callback(static fn(\Qualimetrix\Reporting\Contract\Formatting\FormatterContext $context): bool => $context->verbose),
        )->willReturn(new FormattedReport('{}'));
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);
        $exit = $this->publishRenderedResults(
            $this->presenter($registry),
            [],
            $result,
            $this->input(),
            new BufferedOutput(\Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE),
            AbsolutePath::fromString('/project'),
            $this->targets(),
            new OutputFormat('json'),
            new ExitPolicy(),
            filterResult: $filtered,
        );
        self::assertSame(0, $exit);
    }

    #[Test]
    #[DataProvider('provideSerializedPayloads')]
    public function itWritesSerializedPayloadsByteForByte(string $payload): void
    {
        $output = new BufferedOutput();

        OutputHelper::write($output, $payload);

        self::assertSame($payload, $output->fetch());
    }

    /** @return iterable<string, array{string}> */
    public static function provideSerializedPayloads(): iterable
    {
        yield 'HTML' => ["<!DOCTYPE html><html><body><finding id=\"1\">literal <tag></finding></body></html>\n"];
        yield 'Checkstyle XML' => ["<?xml version=\"1.0\"?><checkstyle><file name=\"src/<literal>.php\"/></checkstyle>\n"];
        yield 'JSON' => ["{\"message\":\"literal <tag>\",\"node\":\"<element/>\"}\n"];
        yield 'DOT' => ["digraph Dependencies { \"<literal>\" -> \"Target\"; }\n"];
        yield 'text' => ["Finding: literal <tag> must remain verbatim\n"];
    }

    #[Test]
    public function itLeavesDiagnosticsOnSymfonyFormattedOutput(): void
    {
        $output = new BufferedOutput();

        OutputHelper::write($output, '<payload>literal</payload>');
        $output->writeln('<info>Diagnostic</info>');

        self::assertSame('<payload>literal</payload>Diagnostic' . "\n", $output->fetch());
    }

    #[Test]
    public function itUsesTheExplicitResolvedFormatAndProjectRoot(): void
    {
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->expects(self::once())->method('format')->willReturn(new FormattedReport('rendered'));

        $registry = $this->createMock(FormatterRegistryInterface::class);
        $registry->expects(self::once())->method('get')->with('json')->willReturn($formatter);

        $output = new BufferedOutput();
        $exit = $this->publishRenderedResults(
            $this->presenter($registry),
            [],
            $this->analysisResult(),
            $this->input(['--format' => 'text']),
            $output,
            AbsolutePath::fromString('/project'),
            $this->targets(),
            outputFormat: new OutputFormat('json'),
            exitPolicy: new ExitPolicy(),
        );

        self::assertSame(0, $exit);
        self::assertStringContainsString('rendered', $output->fetch());
    }

    #[Test]
    public function itAppliesTheExplicitExitPolicyWithoutAConfigurationProvider(): void
    {
        $formatter = self::createStub(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->method('format')->willReturn(new FormattedReport(''));
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);
        $finding = $this->finding(Severity::Warning);

        $exit = $this->publishRenderedResults(
            $this->presenter($registry),
            [$finding],
            $this->analysisResult([$finding]),
            $this->input(),
            new BufferedOutput(),
            AbsolutePath::fromString('/project'),
            $this->targets(),
            outputFormat: new OutputFormat(),
            exitPolicy: new ExitPolicy(Severity::Warning),
        );

        self::assertSame(Severity::Warning->getExitCode(), $exit);
    }

    #[Test]
    public function itDefaultsToErrorOnlyExitBehavior(): void
    {
        $formatter = self::createStub(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->method('format')->willReturn(new FormattedReport(''));
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);
        $finding = $this->finding(Severity::Warning);

        self::assertSame(0, $this->publishRenderedResults(
            $this->presenter($registry),
            [$finding],
            $this->analysisResult([$finding]),
            $this->input(),
            new BufferedOutput(),
            AbsolutePath::fromString('/project'),
            $this->targets(),
            new OutputFormat(),
            new ExitPolicy(),
        ));
    }

    #[Test]
    public function itRelativizesOnlyTheProjectRootPrefixInCoverageFailureMessages(): void
    {
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->expects(self::once())->method('format')->willReturnCallback(
            static function (Report $report): FormattedReport {
                self::assertNotNull($report->coverage);
                self::assertSame(
                    'Parse error in src/Broken.php; dependency /external/project/shared.php',
                    $report->coverage->failures[0]->message,
                );

                return new FormattedReport('');
            },
        );
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);
        $coverage = new AnalysisCoverage([], [], [new AnalysisFailure(
            RelativePath::fromString('src/Broken.php'),
            AnalysisFailureKind::Parse,
            'Parse error in /project/src/Broken.php; dependency /external/project/shared.php',
        )]);

        $this->publishRenderedResults(
            $this->presenter($registry),
            [],
            $this->analysisResult(coverage: $coverage),
            $this->input(),
            new BufferedOutput(),
            AbsolutePath::fromString('/project'),
            $this->targets(),
            new OutputFormat(),
            new ExitPolicy(),
        );
    }

    /**
     * An unwritable `--output` target is refused before analysis runs. The counter
     * evidence that no analysis ran lives in {@see \Qualimetrix\Infrastructure\Console\Check\CheckCommand::doExecute()},
     * which calls this precheck before analysis — this test pins the
     * precheck itself, in isolation from that ordering.
     */
    #[Test]
    public function itRefusesAnUnwritableOutputTargetBeforeAnalysis(): void
    {
        $dir = sys_get_temp_dir() . '/qmx-result-presenter-precheck-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);
        chmod($dir, 0o555);

        try {
            $this->presenter(self::createStub(FormatterRegistryInterface::class))
                ->publication->assertOutputIsWritable($this->input(['--output' => $dir . '/report.json']), $this->targets());
            self::fail('An unwritable --output directory must be refused before analysis runs.');
        } catch (EnvironmentRefusal $refusal) {
            self::assertStringContainsString($dir, $refusal->summary());
            self::assertFileDoesNotExist($dir . '/report.json');
        } finally {
            chmod($dir, 0o755);
            rmdir($dir);
        }
    }

    /**
     * A directory passes a check that only asks whether the path is writable,
     * and the write then failed after the analysis.
     */
    #[Test]
    public function itRefusesADirectoryOutputTargetBeforeAnalysis(): void
    {
        $dir = sys_get_temp_dir() . '/qmx-result-presenter-directory-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);

        try {
            $this->presenter(self::createStub(FormatterRegistryInterface::class))
                ->publication->assertOutputIsWritable($this->input(['--output' => $dir]), $this->targets());
            self::fail('A directory named by --output must be refused before analysis runs.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('is a directory', $refusal->summary());
        } finally {
            rmdir($dir);
        }
    }

    /** An existing report is written in place, which needs the file and not its directory. */
    #[Test]
    public function itAcceptsAWritableOutputFileInADirectoryItCannotWrite(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not bind root.');
        }

        self::expectNotToPerformAssertions();

        $dir = sys_get_temp_dir() . '/qmx-result-presenter-sealed-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);
        touch($dir . '/report.json');
        chmod($dir, 0o555);

        try {
            $this->presenter(self::createStub(FormatterRegistryInterface::class))
                ->publication->assertOutputIsWritable($this->input(['--output' => $dir . '/report.json']), $this->targets());
        } finally {
            chmod($dir, 0o755);
            unlink($dir . '/report.json');
            rmdir($dir);
        }
    }

    #[Test]
    public function itAcceptsAWritableOutputTargetOrNoTargetAtAll(): void
    {
        self::expectNotToPerformAssertions();

        $presenter = $this->presenter(self::createStub(FormatterRegistryInterface::class));
        $writableTarget = sys_get_temp_dir() . '/qmx-result-presenter-writable-' . bin2hex(random_bytes(6)) . '.json';

        // Neither call may throw — the assertion is that execution reaches the end.
        $presenter->publication->assertOutputIsWritable($this->input(), $this->targets());
        $presenter->publication->assertOutputIsWritable($this->input(['--output' => $writableTarget]), $this->targets());
    }

    /**
     * A target may fail after it passes judgement and claim. The refusal beats
     * the findings' exit code because the report never reached disk.
     */
    #[Test]
    public function itRefusesInsteadOfSwallowingAWriteFailureAndBeatsTheFindingsExitCode(): void
    {
        $target = sys_get_temp_dir() . '/qmx-result-presenter-fault-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($target, 'old');
        $script = <<<'PHP'
            namespace Qualimetrix\Core\FileTarget\Publication {
                function fwrite($stream, string $bytes): int|false
                {
                    ++$GLOBALS['qmx_report_hit'];
                    return 0;
                }
            }
            namespace {
                require $argv[1];
                require $argv[2];
                $GLOBALS['qmx_report_hit'] = 0;
                $fixture = new \Qualimetrix\Tests\Infrastructure\Console\Integration\ReportAssemblerTest('itRefusesInsteadOfSwallowingAWriteFailureAndBeatsTheFindingsExitCode');
                $stub = new \ReflectionMethod(\PHPUnit\Framework\TestCase::class, 'createStub');
                $formatter = $stub->invoke(null, \Qualimetrix\Reporting\Contract\Formatting\FormatterInterface::class);
                $formatter->method('getDefaultGroupBy')->willReturn(\Qualimetrix\Reporting\Contract\Formatting\GroupBy::None);
                $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
                $formatter->method('format')->willReturn(new \Qualimetrix\Reporting\Publication\FormattedReport('rendered'));
                $registry = $stub->invoke(null, \Qualimetrix\Reporting\Contract\Formatting\FormatterRegistryInterface::class);
                $registry->method('get')->willReturn($formatter);
                $method = static fn (string $name, ...$args) => (new \ReflectionMethod($fixture, $name))->invoke($fixture, ...$args);
                $finding = $method('finding', \Qualimetrix\Analysis\Finding\Contract\Severity::Error);
                $targets = $method('targets');
                $targets->judge('--output', $argv[3]);
                $targets->claim(static fn(): null => null);
                try {
                    $exit = $method('publishRenderedResults', $method('presenter', $registry),
                        [$finding],
                        $method('analysisResult', [$finding]),
                        $method('input', ['--output' => $argv[3]]),
                        new \Symfony\Component\Console\Output\BufferedOutput(),
                        \Qualimetrix\Core\Path\AbsolutePath::fromString('/project'),
                        $targets,
                        new \Qualimetrix\Reporting\Contract\OutputFormat(),
                        new \Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitPolicy(),
                    );
                    $failure = null;
                } catch (\Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal $caught) {
                    $exit = null;
                    $failure = $caught->summary();
                }
                $targets->abandon();
                echo json_encode(['hit' => $GLOBALS['qmx_report_hit'], 'exit' => $exit, 'failure' => $failure, 'content' => file_get_contents($argv[3])]);
            }
            PHP;

        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', __FILE__, $target]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            $result = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertGreaterThan(0, $result['hit']);
            self::assertNull($result['exit']);
            self::assertStringContainsString('--output', $result['failure']);
            self::assertSame('old', $result['content']);
        } finally {
            unlink($target);
        }
    }

    /**
     * `--namespace` selects what the report shows, so a value
     * naming nothing empties the report instead of failing the run — the same
     * `No violations found.` a genuinely clean subtree produces. The pair below
     * is the discriminator: one exit code each, and the refusal says which.
     */
    #[Test]
    public function itRefusesANamespaceThatSelectsNothingInTheRun(): void
    {
        try {
            $this->drillDownExit('--namespace', 'Zzz\\Nope');
            self::fail('A --namespace matching nothing must be refused, not silently emptied.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('Zzz\\Nope', $refusal->summary());
            self::assertStringContainsString('matched none of the', $refusal->summary());
        }
    }

    #[Test]
    public function itPresentsANamespaceThatExistsAndIsClean(): void
    {
        self::assertSame(0, $this->drillDownExit('--namespace', 'Demo\\Alpha'));
    }

    /** The same refusal behavior applies to the class selector. */
    #[Test]
    public function itRefusesAClassThatSelectsNothingInTheRun(): void
    {
        try {
            $this->drillDownExit('--class', 'Zzz\\Nope\\Thing');
            self::fail('A --class matching nothing must be refused, not silently emptied.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('Zzz\\Nope\\Thing', $refusal->summary());
            self::assertStringContainsString('matched none of the', $refusal->summary());
        }
    }

    #[Test]
    public function itPresentsAClassThatExistsAndIsClean(): void
    {
        self::assertSame(0, $this->drillDownExit('--class', 'Demo\\Alpha\\Widget'));
    }

    /**
     * The namespace tree is optional on {@see AnalysisResult}, so the check has
     * to reach its verdict from the metric repository alone. Both verdicts are
     * pinned, because "no tree" must not become "refuse everything" any more
     * than it becomes "accept everything".
     */
    #[Test]
    public function itReachesBothVerdictsWithoutANamespaceTree(): void
    {
        self::assertSame(0, $this->drillDownExit('--namespace', 'Demo\\Alpha', null));

        $this->expectException(ConfigurationRefusal::class);
        $this->drillDownExit('--namespace', 'Zzz\\Nope', null);
    }

    #[Test]
    public function itBindsANamespaceTheTreeKnowsAndTheMetricsDoNot(): void
    {
        self::assertSame(
            0,
            $this->drillDownExit('--namespace', 'Demo\\Gamma', new NamespaceTree(['Demo\\Gamma'])),
        );
    }

    /**
     * The mutually exclusive pair is settled by {@see FormatterContextFactory}
     * before either binding is looked up, so the earlier, more specific refusal
     * is the one the user sees.
     */
    #[Test]
    public function itKeepsTheMutuallyExclusivePairRefusedByItsOwnMessage(): void
    {
        $formatter = self::createStub(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);

        try {
            $this->publishRenderedResults(
                $this->presenter($registry),
                [],
                $this->analysisResult(metrics: $this->analyzedRepository()),
                $this->input(['--namespace' => 'Zzz\\Nope', '--class' => 'Zzz\\Nope\\Thing']),
                new BufferedOutput(),
                AbsolutePath::fromString('/project'),
                $this->targets(),
                new OutputFormat(),
                new ExitPolicy(),
            );
            self::fail('Passing both --namespace and --class must stay refused.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('mutually exclusive', $refusal->summary());
        }
    }

    private function targets(): RunTargets
    {
        return new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
    }

    #[Test]
    public function itRepairsProseAtPublicationAndReportsStructuredRepairOnStderr(): void
    {
        foreach ([\Qualimetrix\Reporting\Publication\PublicationKind::Prose, \Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument] as $kind) {
            $formatter = self::createStub(FormatterInterface::class);
            $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
            $formatter->method('publicationKind')->willReturn($kind);
            $body = $kind === \Qualimetrix\Reporting\Publication\PublicationKind::Prose ? "Café K\xFF — body" : '{"message":"K%FF — body"}';
            $formatter->method('format')->willReturn(new FormattedReport($body, $kind === \Qualimetrix\Reporting\Publication\PublicationKind::Prose ? 0 : 3));
            $registry = self::createStub(FormatterRegistryInterface::class);
            $registry->method('get')->willReturn($formatter);
            $output = new \Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput(stderrDecorated: false);
            $this->publishRenderedResults(
                $this->presenter($registry),
                [],
                $this->analysisResult(),
                $this->input(),
                $output,
                AbsolutePath::fromString('/project'),
                $this->targets(),
                new OutputFormat(),
                new ExitPolicy(),
            );
            $stream = $output->getStream();
            rewind($stream);
            $published = stream_get_contents($stream);
            self::assertIsString($published);
            self::assertTrue(mb_check_encoding($published, 'UTF-8'));
            self::assertStringContainsString('K%FF', $published);
            self::assertStringContainsString($kind === \Qualimetrix\Reporting\Publication\PublicationKind::Prose ? '1 published string(s)' : '3 published string(s)', $output->errorOutputContent());
            if ($kind === \Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument) {
                self::assertSame($body, $published);
            }
        }
    }

    private function presenter(FormatterRegistryInterface $registry): \Qualimetrix\Tests\Infrastructure\Console\Support\ReportPresentationFixture
    {
        $session = new ProfileSession();
        $definitions = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $definitions->method('all')->willReturn([]);
        $remediation = new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), StubRemediationMinutes::withRealValues());

        $error = new ErrorStream();
        $contexts = new FormatterContextFactory($registry, self::createStub(\Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface::class));
        return new \Qualimetrix\Tests\Infrastructure\Console\Support\ReportPresentationFixture(
            new ReportAssembler(
                new FindingFilter(),
                new SummaryEnricher(
                    new DebtCalculator($remediation),
                    new ImpactCalculator(new ClassRankResolver(), $remediation),
                    new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $definitions),
                ),
                self::createStub(RuleConfigurationInterface::class),
            ),
            new \Qualimetrix\Infrastructure\Console\CheckReport\FormatBinding\ReportFormatter($registry, $contexts, $error),
            $contexts,
            new ExitCodeResolver(StubChannelDeclarationRegistry::withDefaults()),
            new \Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\ReportPublication($error),
        );
    }

    /** @param array<string, mixed> $options */
    private function input(array $options = []): ArrayInput
    {
        $definition = new InputDefinition([
            new InputOption('format', null, InputOption::VALUE_REQUIRED),
            new InputOption('output', null, InputOption::VALUE_REQUIRED),
            new InputOption('profile', null, InputOption::VALUE_OPTIONAL),
            new InputOption('profile-format', null, InputOption::VALUE_REQUIRED),
            new InputOption('group-by', null, InputOption::VALUE_REQUIRED),
            new InputOption('format-opt', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, '', []),
            new InputOption('detail', null, InputOption::VALUE_OPTIONAL, '', false),
            new InputOption('top', null, InputOption::VALUE_REQUIRED),
            new InputOption('all', null, InputOption::VALUE_NONE),
            new InputOption('namespace', null, InputOption::VALUE_REQUIRED),
            new InputOption('class', null, InputOption::VALUE_REQUIRED),
        ]);

        return new ArrayInput($options, $definition);
    }

    /** @param list<Finding> $findings */
    private function analysisResult(
        array $findings = [],
        ?AnalysisCoverage $coverage = null,
        ?InMemoryMetricRepository $metrics = null,
        ?NamespaceTree $namespaceTree = null,
    ): AnalysisResult {
        return AnalysisResult::fromRun(
            measured: new MeasuredRunResult(
                repository: $metrics ?? new InMemoryMetricRepository(),
                coverage: $coverage ?? new AnalysisCoverage([], [], []),
                namespaceTree: $namespaceTree,
                projectScope: null,
                duration: 0.1,
                subjectCoverage: \Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts::fromMeasured(new \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement(), [], []),
            ),
            directives: new DirectiveObservations(
                suppressions: [],
                thresholdOverrides: [],
            ),
            ruleExecution: null,
            latePublished: $findings,
        );
    }

    /** A run that measured one class, so a drill-down value has something to bind to. */
    private function analyzedRepository(): InMemoryMetricRepository
    {
        $repository = new InMemoryMetricRepository();
        $repository->addSubject(
            \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(
                SymbolPath::forClass('Demo\\Alpha', 'Widget'),
                RelativePath::fromString('src/Alpha/Widget.php'),
                \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0),
            )),
            new MetricBag(),
            RelativePath::fromString('src/Alpha/Widget.php'),
            5,
        );

        return $repository;
    }

    /**
     * @param list<Finding> $findings
     * @param list<array{message: string, source: list<array<string, mixed>>}> $configurationDiagnostics
     */
    private function publishRenderedResults(
        \Qualimetrix\Tests\Infrastructure\Console\Support\ReportPresentationFixture $presenter,
        array $findings,
        AnalysisResult $analysisResult,
        InputInterface $input,
        OutputInterface $output,
        AbsolutePath $projectRoot,
        RunTargets $runTargets,
        OutputFormat $outputFormat,
        ExitPolicy $exitPolicy,
        ?GitScope $reportScope = null,
        ?FindingProjectionResult $filterResult = null,
        ?FindingProjectionOptions $projectionOptions = null,
        ?NamespacePattern $namespacePattern = null,
        ?ReportProjectScope $projectScope = null,
        array $configurationDiagnostics = [],
    ): int {
        $context = $presenter->formatter->context($input, $output, $projectRoot, $outputFormat, $reportScope !== null, $namespacePattern);
        $projection = $filterResult ?? new FindingProjectionResult($findings, new \Qualimetrix\Analysis\Policy\Inline\Contract\AnnotationSuppressionResult($findings, [], []));
        $suppressionOptions = ($outputFormat->value === 'suppressed' || ($input->hasOption('show-suppressed') && $input->getOption('show-suppressed') === true)) && $projectionOptions !== null && $analysisResult->ruleExecution !== null
            ? $projectionOptions
            : null;
        $report = $presenter->assembler->assemble($analysisResult, $projection, $context->context, $projectScope, $configurationDiagnostics, $suppressionOptions);
        $formatted = $presenter->formatter->format($report, $context, $output);
        $exit = $presenter->exit->resolve($findings, $report->coverage, $exitPolicy)->exitCode;
        $stdout = $input->getOption('output') === null;
        if ($stdout) {
            $runTargets->reportOnStandardOutput();
            $runTargets->claim(static fn(): null => null);
        }
        try {
            $presenter->publication->publishReport(new \Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\RenderedCheckReport($formatted, $outputFormat->value, $exit, []), $input, $output, $runTargets);
        } finally {
            if ($stdout) {
                $runTargets->abandon();
            }
        }
        return $exit;
    }

    private function drillDownExit(string $option, string $value, ?NamespaceTree $namespaceTree = null): int
    {
        $formatter = self::createStub(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->method('format')->willReturn(new FormattedReport('No violations found.'));
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);

        return $this->publishRenderedResults(
            $this->presenter($registry),
            [],
            $this->analysisResult(metrics: $this->analyzedRepository(), namespaceTree: $namespaceTree),
            $this->input([$option => $option === '--namespace' ? 'subtree:' . $value : $value]),
            new BufferedOutput(),
            AbsolutePath::fromString('/project'),
            $this->targets(),
            new OutputFormat(),
            new ExitPolicy(),
        );
    }

    private function finding(Severity $severity): Finding
    {
        $path = RelativePath::fromString('src/Subject.php');
        $symbol = SymbolPath::forFile($path);

        return new Finding(
            location: new Location($path, 1),
            subject: MetricSubject::aggregate($symbol),
            symbolPath: $symbol,
            ruleName: 'fixture.rule',
            code: 'fixture.rule',
            message: 'Fixture',
            severity: $severity,
        );
    }

    #[Test]
    public function itCarriesSuccessfulAbsencesAndUsesOnlyTheResolvedJsonQuietRoute(): void
    {
        $summary = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary([
            new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricValueAbsence(
                'computed.custom',
                \Qualimetrix\Core\Symbol\SymbolLevel::Project,
                2,
                1,
                ['missing.input'],
                [\Qualimetrix\Core\Symbol\MetricSubject::aggregate(\Qualimetrix\Core\Symbol\SymbolPath::forProject())],
            ),
        ]);
        $payload = "{\"custom\":\"<info>literal</info>\"}\n";
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->method('getDefaultGroupBy')->willReturn(GroupBy::None);
        $formatter->method('publicationKind')->willReturn(\Qualimetrix\Reporting\Publication\PublicationKind::JsonDocument);
        $formatter->expects(self::exactly(2))->method('format')->with(self::callback(static fn(Report $report): bool => $report->computedMetricEvaluation === $summary), self::anything())->willReturn(new FormattedReport($payload));
        $registry = self::createStub(FormatterRegistryInterface::class);
        $registry->method('get')->willReturn($formatter);
        $result = AnalysisResult::fromRun(
            $this->analysisResult()->measured,
            new DirectiveObservations([], []),
            null,
            [],
            computedMetricEvaluation: $summary,
        );
        foreach (['json', 'metrics-json'] as $format) {
            $output = new BufferedOutput(\Symfony\Component\Console\Output\OutputInterface::VERBOSITY_QUIET, true);
            $exit = $this->publishRenderedResults($this->presenter($registry), [], $result, $this->input(['--format' => 'text']), $output, AbsolutePath::fromString('/project'), $this->targets(), new OutputFormat($format), new ExitPolicy());
            self::assertSame(0, $exit);
            self::assertSame($payload, $output->fetch());
        }
    }

    #[Test]
    public function itPublishesBothCustomAbsencesThroughTheNativeQuietJsonPipeline(): void
    {
        $directory = sys_get_temp_dir() . '/qmx_atomic_publication_' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        try {
            self::assertNotFalse(file_put_contents($directory . '/Fixture.php', <<<'PHP'
                <?php
                namespace NativePublication;
                class One { public function run(): int { return 1; } }
                class Two { public function run(): int { return 2; } }
                class Pair {
                    private int $shared = 0;
                    public function first(): int { return $this->shared; }
                    public function second(): int { return $this->shared; }
                }
                PHP));
            self::assertNotFalse(file_put_contents($directory . '/qmx.yaml', <<<'YAML'
                computed_metrics:
                  computed.missing:
                    formula: 'm["cohesion.tcc"]'
                    levels: [class]
                  computed.nil:
                    formula: 'null'
                    levels: [project]
                YAML));
            $process = new \Symfony\Component\Process\Process([
                \PHP_BINARY, 'bin/qmx', '--working-dir=' . $directory, 'check', '.',
                '--config=qmx.yaml', '--workers=0', '--no-cache', '--no-progress', '--format=json', '--quiet',
            ], \dirname(__DIR__, 4));
            self::assertSame(0, $process->run(), $process->getErrorOutput());
            self::assertSame('', $process->getErrorOutput());
            $document = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertCount(2, $document['computedMetricOutcomes']);
            self::assertSame('computed.missing', $document['computedMetricOutcomes'][0]['metric']);
            self::assertSame(2, $document['computedMetricOutcomes'][0]['missingKeysCount']);
            self::assertSame(['cohesion.tcc'], $document['computedMetricOutcomes'][0]['missingKeys']);
            self::assertCount(2, $document['computedMetricOutcomes'][0]['subjects']);
            self::assertSame('computed.nil', $document['computedMetricOutcomes'][1]['metric']);
            self::assertSame(1, $document['computedMetricOutcomes'][1]['noValueCount']);
            self::assertArrayHasKey('cohesion', $document['health']);
            $silent = new \Symfony\Component\Process\Process([
                \PHP_BINARY, 'bin/qmx', '--working-dir=' . $directory, 'check', '.',
                '--config=qmx.yaml', '--workers=0', '--no-cache', '--no-progress', '--format=json', '--silent',
            ], \dirname(__DIR__, 4));
            self::assertSame(0, $silent->run(), $silent->getErrorOutput());
            $silentDocument = json_decode($silent->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame($document['computedMetricOutcomes'], $silentDocument['computedMetricOutcomes']);
            self::assertSame($document['health'], $silentDocument['health']);
            self::assertSame('', $silent->getErrorOutput());
            self::assertNotFalse(file_put_contents($directory . '/qmx.yaml', "\nformat: json\n", \FILE_APPEND));
            $configured = new \Symfony\Component\Process\Process([
                \PHP_BINARY, 'bin/qmx', '--working-dir=' . $directory, 'check', '.',
                '--config=qmx.yaml', '--workers=0', '--no-cache', '--no-progress', '--quiet',
            ], \dirname(__DIR__, 4));
            self::assertSame(0, $configured->run(), $configured->getErrorOutput());
            self::assertSame('', $configured->getErrorOutput());
            $configuredDocument = json_decode($configured->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame($document['computedMetricOutcomes'], $configuredDocument['computedMetricOutcomes']);

        } finally {
            foreach (['Fixture.php', 'qmx.yaml'] as $file) {
                if (is_file($directory . '/' . $file)) {
                    unlink($directory . '/' . $file);
                }
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itPublishesRulePopulationThroughRealVerboseQuietSilentAndFileRoutes(): void
    {
        $directory = sys_get_temp_dir() . '/qmx_prose_population_' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        try {
            self::assertNotFalse(file_put_contents($directory . '/Fixture.php', '<?php function fixture(bool $isActive): void {}'));
            self::assertNotFalse(file_put_contents($directory . '/qmx.yaml', "rules: {}\n"));
            $base = [\PHP_BINARY, 'bin/qmx', '--working-dir=' . $directory, 'check', '.', '--config=qmx.yaml', '--workers=0', '--no-cache', '--no-progress', '--only-rule=code-smell.boolean-argument', '--format=text'];
            $normal = new \Symfony\Component\Process\Process($base, \dirname(__DIR__, 4));
            self::assertSame(0, $normal->run(), $normal->getErrorOutput());
            self::assertStringNotContainsString('Rule population incomplete', $normal->getOutput());
            self::assertStringNotContainsString('occurrence: 0 judged, 1 not judged', $normal->getOutput());
            self::assertStringNotContainsString('gate allowed-extra', $normal->getOutput());
            $verbose = new \Symfony\Component\Process\Process([...$base, '-v'], \dirname(__DIR__, 4));
            self::assertSame(0, $verbose->run(), $verbose->getErrorOutput());
            self::assertStringContainsString('code-smell.boolean-argument / code-smell.boolean-argument (callable), gate allowed-extra', $verbose->getOutput());
            foreach (['--quiet', '--silent'] as $flag) {
                $muted = new \Symfony\Component\Process\Process([...$base, $flag], \dirname(__DIR__, 4));
                self::assertSame(0, $muted->run(), $muted->getErrorOutput());
                self::assertSame($normal->getOutput(), $muted->getOutput());
                self::assertSame('', $muted->getErrorOutput());
            }
            $file = new \Symfony\Component\Process\Process([...$base, '-v', '--output=report.txt'], \dirname(__DIR__, 4));
            self::assertSame(0, $file->run(), $file->getErrorOutput());
            $body = file_get_contents($directory . '/report.txt');
            self::assertNotFalse($body);
            self::assertStringContainsString('gate allowed-extra', $body);
            self::assertStringNotContainsString('Rule population incomplete', $file->getOutput());
        } finally {
            foreach (['Fixture.php', 'qmx.yaml', 'report.txt'] as $name) {
                if (is_file($directory . '/' . $name)) {
                    unlink($directory . '/' . $name);
                }
            }
            rmdir($directory);
        }
    }

}
