<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\LongParameterListRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelIdentityInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleDefinitionInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntryMode;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineEntryParser;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineLoader;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineWriter;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanationService;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineConfiguredThresholds;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubBaselineRun;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubRuleCoverage;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `baseline:explain` answers "which boundary is actually in force, and who
 * set it" — a question three sources answer at once.
 */
#[CoversClass(BaselineExplainCommand::class)]
#[CoversClass(BaselineConfiguredThresholds::class)]
final class BaselineExplainCommandTest extends TestCase
{
    private const string CCN_CHANNEL = 'complexity.ccn';
    private const string CBO_CHANNEL = 'coupling.cbo';
    private const string LONG_PARAMETER_LIST_CHANNEL = 'code-smell.long-parameter-list';
    private const string SYMBOL_FILE = 'src/OrderService.php';

    private string $tempDir;
    private string $baselinePath;

    protected function setUp(): void
    {
        $this->tempDir = TempDirectory::create('qmx-baseline-explain-');
        $this->baselinePath = $this->tempDir . '/baseline.json';
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->tempDir);
    }

    #[Test]
    public function itRequiresCanonicalPercentSpellingAndSuggestsTheKnownSubject(): void
    {
        $canonical = 'file:src/100%25.php';
        $this->writeBaseline([
            new BaselineEntry(new BaselineIdentity($canonical, new FindingChannel('duplication.clone')), [10], 1),
        ]);
        $found = $this->execute([], ['--baseline' => $this->baselinePath], subjectKey: $canonical);
        self::assertSame(0, $found->getStatusCode(), $found->getErrorOutput());
        self::assertStringContainsString($canonical, $found->getDisplay());

        $unknown = $this->execute([], ['--baseline' => $this->baselinePath], subjectKey: 'file:src/100%.php');
        self::assertSame(3, $unknown->getStatusCode());
        self::assertStringContainsString('Unknown subject', $unknown->getErrorOutput());
        self::assertStringContainsString('Canonical spelling: ' . $canonical, $unknown->getErrorOutput());
    }

    #[Test]
    public function itReportsAnIntentionallyEmptyRunWithoutClaimingSubjectRemediation(): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/src/Legacy.php', '<?php namespace Sample; final class Legacy {}');
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Sample\\\\":"src/"}}}');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\ncache: {enabled: false}\n");
        $previous = getcwd();
        self::assertNotFalse($previous);
        try {
            chdir($this->tempDir);
            $command = (new ContainerFactory())->create()->get(BaselineExplainCommand::class);
            self::assertInstanceOf(BaselineExplainCommand::class, $command);
            $tester = new CommandTester($command);
            $tester->execute(['subject' => 'file:src/Legacy.php', '--workers' => '0'], ['capture_stderr_separately' => true]);
        } finally {
            chdir($previous);
        }

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('1 named path(s) left out by exclude patterns', $tester->getErrorOutput());
        self::assertStringNotContainsString('Subject:', $tester->getDisplay());
        self::assertStringContainsString(ProductIdentity::pointerText(), $tester->getDisplay());
    }

    /**
     * All three sources on one line each: what the baseline accepted, what
     * `qmx.yaml` configures, and the annotation that moved the boundary for
     * this symbol alone. Any two of them agreeing is not the point — a user
     * looking at a finding they thought was suppressed needs to see which one
     * is deciding.
     */
    #[Test]
    public function itReturnsNumericBoundariesAndAnnotationAxesInOneDocument(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [25.0], 1)]);
        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 31.0)],
            ['--baseline' => $this->baselinePath, '--format' => 'json'],
            [self::SYMBOL_FILE => [new ThresholdOverride('complexity.ccn', 0, null, 1, self::subject($symbol), ControlScope::Callable, 99)]],
        );
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $answer = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('current', $answer['status']);
        self::assertSame([], $answer['decisions']);
        $row = $answer['boundaries'][0];
        self::assertSame([31.0], $row['current']['magnitudes']);
        self::assertSame([25.0], $row['baseline']['ceiling']['magnitudes']);
        self::assertSame(10, $row['configuredThreshold']['value']);
        self::assertSame(['rule' => 'complexity.ccn', 'line' => 1, 'warning' => 0, 'error' => null], $row['annotation']);
    }

    #[Test]
    public function itRefusesUnsupportedFormatsAndReturnsAnEnvelopeForUnknownSubjects(): void
    {
        self::assertSame(3, $this->execute([], ['--format' => 'yaml'])->getStatusCode());
        $tester = $this->execute([], ['--format' => 'json']);
        self::assertSame(3, $tester->getStatusCode());
        self::assertSame(3, json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
    }

    #[Test]
    public function itPrintsAllThreeSources(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');

        $this->writeBaseline([
            new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [25.0], 1),
        ]);

        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 31.0)],
            ['--baseline' => $this->baselinePath],
            [self::SYMBOL_FILE => [new ThresholdOverride(
                'complexity.ccn',
                40,
                60,
                1,
                self::subject($symbol),
                ControlScope::Callable,
                99,
            )]],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $display = $tester->getDisplay();
        self::assertStringContainsString('baseline:      accepted 25', $display);
        self::assertStringContainsString('now:           31', $display);
        self::assertStringContainsString('qmx.yaml:      10', $display);
        self::assertStringContainsString('warning=40 error=60', $display);
    }

    /**
     * A configured 0 and no configured threshold at all lead to opposite
     * conclusions, so they must not print the same way.
     */
    #[Test]
    public function itSpellsAnAbsentSourceDifferentlyFromAZero(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $findings = [self::finding($symbol, self::CCN_CHANNEL, 31.0)];

        $withZero = $this->execute($findings, [], [], ['complexity.ccn' => ['callable' => ['warning' => 0, 'error' => 5]]]);
        $withNothing = $this->execute($findings, [], [], [], registerRules: false);

        self::assertStringContainsString('qmx.yaml:      0', $withZero->getDisplay());
        self::assertStringContainsString('qmx.yaml:      (not resolvable from configuration)', $withNothing->getDisplay());
        self::assertStringContainsString('baseline:      (none)', $withNothing->getDisplay());
        self::assertStringContainsString('annotation:    (none)', $withNothing->getDisplay());
    }

    /**
     * `coupling.cbo` changes meaning with its `scope` option, so a
     * stored magnitude can end up bounding a differently-meaning quantity.
     * Nothing detects that without storing the configuration that produced
     * the number — so both numbers are printed where a user would look.
     */
    #[Test]
    public function itPrintsTheStoredAndTheCurrentNumberOnADriftingChannel(): void
    {
        $symbol = SymbolPath::forClass('App', 'OrderService');

        $this->writeBaseline([
            new BaselineEntry(self::identity($symbol, self::CBO_CHANNEL), [12.0], 1),
        ]);

        $tester = $this->executeForClass(
            [self::finding($symbol, self::CBO_CHANNEL, 19.0)],
            ['--baseline' => $this->baselinePath, '--channel' => self::CBO_CHANNEL],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('baseline:      accepted 12', $tester->getDisplay());
        self::assertStringContainsString('now:           19', $tester->getDisplay());
    }

    /**
     * One channel judged against two thresholds prints neither.
     *
     * `LongParameterListRule` emits `code-smell.long-parameter-list` for an
     * ordinary method against `warning: 4` and for a readonly value object's
     * constructor against `voWarning: 8`, and the channel carries nothing
     * that says which. Resolving it by property-name convention picks the
     * generic `warning`, so a nine-parameter VO constructor — measured
     * against 8, and therefore only just over — is explained as "qmx.yaml
     * says 4". A number a user acts on is worse wrong than missing, so the
     * ambiguity is reported as one, in the spelling already reserved for a
     * boundary that cannot be read from configuration and already distinct
     * from a configured `0`.
     */
    #[Test]
    public function itRefusesToPickOneOfTwoThresholdsAChannelIsJudgedAgainst(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', '__construct');

        $tester = $this->execute(
            [self::finding($symbol, self::LONG_PARAMETER_LIST_CHANNEL, 9.0)],
            [],
            [],
            [],
            ruleClasses: [LongParameterListRule::class],
            symbol: $symbol,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $display = $tester->getDisplay();
        self::assertStringContainsString('qmx.yaml:      (not resolvable from configuration)', $display);
        self::assertStringNotContainsString('qmx.yaml:      4', $display);
        self::assertStringNotContainsString('qmx.yaml:      8', $display);
        self::assertStringNotContainsString('qmx.yaml:      0', $display);
    }

    /**
     * The counterpart, so the rule above cannot be satisfied by giving up on
     * every channel: one warning boundary, one answer, printed.
     */
    #[Test]
    public function itStillResolvesAChannelWhoseOptionsHoldOneBoundary(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');

        $tester = $this->execute([self::finding($symbol, self::CCN_CHANNEL, 31.0)]);

        self::assertStringContainsString('qmx.yaml:      10', $tester->getDisplay());
    }

    #[Test]
    public function itRejectsAChannelWrittenInTheRetiredPairForm(): void
    {
        $tester = $this->execute([], ['--channel' => 'complexity.ccn#complexity.ccn']);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Write "complexity.ccn"', $tester->getErrorOutput());
    }

    #[Test]
    public function itRejectsAnUnknownChannel(): void
    {
        $tester = $this->execute([], ['--channel' => 'no.such.channel']);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('declared by no rule', $tester->getErrorOutput());
        self::assertStringContainsString('no.such.channel', $tester->getErrorOutput());
    }

    #[Test]
    public function itAcceptsAChannelTheRegistryNoLongerDeclaresWhenTheLoadedBaselineStillCarriesIt(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([
            new BaselineEntry(self::identity($symbol, 'renamed.channel'), [25.0], 1),
        ]);

        // 'renamed.channel' is declared by no rule this test registers, so
        // the entry loads inert (`InertEntryReason::UndeclaredChannel`) and
        // addressability comes from the loaded baseline alone: a channel a
        // rename map has
        // already carried a baseline onto is a legitimate `--channel` before
        // the release declaring it lands. The entry has no accepted level the
        // ceiling could read, so it is named as present and not applied.
        $tester = $this->execute(
            [],
            ['--baseline' => $this->baselinePath, '--channel' => 'renamed.channel'],
            symbol: $symbol,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Channel: renamed.channel', $tester->getDisplay());
        self::assertStringContainsString('baseline:      inert: not compared: undeclared-channel (channel is not declared', $tester->getDisplay());
        $json = $this->execute([], ['--baseline' => $this->baselinePath, '--channel' => 'renamed.channel', '--format' => 'json']);
        $answer = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('baseline-only', $answer['status']);
        self::assertSame('undeclared-channel', $answer['boundaries'][0]['baseline']['inert']['reason']);
    }

    #[Test]
    public function itRejectsAnUnknownSubjectEvenWhenAChannelWasExplicitlyRequested(): void
    {
        $tester = $this->execute(
            [],
            ['--channel' => self::CCN_CHANNEL],
            symbol: SymbolPath::forMethod('App', 'Missing', 'method'),
        );

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Unknown subject', $tester->getErrorOutput());
    }

    #[Test]
    public function itExplainsThatABaselineOnlySubjectIsAbsentFromTheCurrentRun(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([
            new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [25.0], 1),
        ]);

        $tester = $this->execute(
            [],
            ['--baseline' => $this->baselinePath, '--channel' => self::CCN_CHANNEL],
            symbol: $symbol,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Baseline only', $tester->getDisplay());
        self::assertStringContainsString('absent from the current analysis scope or result', $tester->getDisplay());
        self::assertStringContainsString('baseline:      accepted 25 (stale)', $tester->getDisplay());
        self::assertStringContainsString('now:           nothing reported', $tester->getDisplay());
    }

    /**
     * The reason `$symbolLocations` exists: an
     * `@qmx-threshold` that raised the limit is normally *why* the rule no
     * longer fires, so the symbol most worth explaining has no finding to
     * read a declaration site off. Without the run's metric repository,
     * `locationForSymbol()` has nothing to search and the annotation prints
     * as "(none)" even though one covers the symbol.
     */
    #[Test]
    public function itPrintsTheAnnotationForASymbolThatViolatesNothing(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');

        $metrics = new InMemoryMetricRepository();
        $metrics->addCallable(new CallableWithMetrics(DeclarationPath::of($symbol, RelativePath::fromString(self::SYMBOL_FILE), DeclarationOrdinal::fromRank(0)), 12, CallableKind::Method, null, null, DeclarationPath::of(SymbolPath::forClass('App', 'OrderService'), DeclarationPath::of($symbol, RelativePath::fromString(self::SYMBOL_FILE), DeclarationOrdinal::fromRank(0))->file, DeclarationOrdinal::fromRank(0)), new MetricBag(), 12));

        $tester = $this->execute(
            measured: [],
            options: ['--channel' => self::CCN_CHANNEL],
            overrides: [self::SYMBOL_FILE => [new ThresholdOverride(
                'complexity.ccn',
                40,
                60,
                1,
                self::subject($symbol),
                ControlScope::Callable,
                99,
            )]],
            symbol: $symbol,
            metrics: $metrics,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('warning=40 error=60', $tester->getDisplay());
    }

    /**
     * An entry the loader turned inert is still in the file, and `check`
     * names it as one that cannot be applied. `explain` answering "(none)"
     * for the same channel would deny a line `check` just printed — the
     * ordinary state of a file carried onto a channel name this build does
     * not declare yet.
     */
    #[Test]
    public function itNamesAnEntryItCannotApplyInsteadOfDenyingIt(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([new BaselineEntry(self::identity($symbol, 'complexity.renamed-ccn'), [25.0], 1)]);

        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 31.0)],
            ['--baseline' => $this->baselinePath, '--channel' => 'complexity.renamed-ccn'],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringNotContainsString('baseline:      not in the baseline', $display);
        self::assertStringContainsString(
            'baseline:      inert: not compared: undeclared-channel (channel is not declared by any rule',
            $display,
        );
    }

    /**
     * A line nothing could read has no identity to explain a boundary for,
     * but it is still a line about this subject, and is named as one.
     */
    #[Test]
    public function itNamesAnUnreadableEntryForTheSubject(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $subjectKey = self::subject($symbol)->toCanonical();
        file_put_contents($this->baselinePath, json_encode([
            'version' => 14,
            'generated' => '2026-09-01T00:00:00+00:00',
            'scope' => ['src'],
            'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
            'entries' => [$subjectKey => [['channel' => 5, 'count' => 1]]],
        ], \JSON_THROW_ON_ERROR));

        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 31.0)],
            ['--baseline' => $this->baselinePath],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Unreadable baseline entry', $tester->getDisplay());
        self::assertStringContainsString('malformed entry', $tester->getDisplay());
    }

    /**
     * `mode: suppress` waives the comparison, so the pair of numbers alone
     * reads as a breach the ceiling will never report.
     */
    #[Test]
    public function itSaysASuppressEntryAcceptsWhateverIsReportedNow(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([
            new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [24.0], 1, BaselineEntryMode::Suppress),
        ]);

        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 32.0)],
            ['--baseline' => $this->baselinePath],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            'baseline:      accepted 24 (mode: suppress, accepted whatever is reported)',
            $tester->getDisplay(),
        );
        self::assertStringContainsString('now:           32', $tester->getDisplay());
    }

    /**
     * The ceiling refuses to compare a group one of whose members reports no
     * finite number, and reports the whole group. Printing the surviving
     * numbers alone would read as a group within its acceptance.
     */
    #[Test]
    public function itSaysAnEntryIsNotAppliedWhenAMemberReportsNoFiniteMagnitude(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [25.0, 25.0], 2)]);

        $unmeasured = new Finding(
            location: new Location(RelativePath::fromString(self::SYMBOL_FILE), 14),
            subject: self::subject($symbol),
            symbolPath: $symbol,
            ruleName: self::CCN_CHANNEL,
            code: self::CCN_CHANNEL,
            message: 'finding',
            severity: Severity::Warning,
            metricValue: null,
        );

        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 20.0), $unmeasured],
            ['--baseline' => $this->baselinePath],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            'now:           2 findings, 1 without a finite magnitude — not compared: the group has members without a finite magnitude',
            $tester->getDisplay(),
        );
    }

    /**
     * An empty group says nothing about the code when the rule producing the
     * channel did not run; "nothing reported" would claim it looked.
     */
    #[Test]
    public function itSaysTheChannelWasNotMeasuredWhenItsRuleDidNotRun(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [25.0], 1)]);

        $tester = $this->execute(
            [],
            ['--baseline' => $this->baselinePath, '--channel' => self::CCN_CHANNEL],
            coverage: StubRuleCoverage::withSkipped(notSelected: [self::CCN_CHANNEL]),
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            'now:           unmeasured (this invocation did not measure this channel at this subject level)',
            $tester->getDisplay(),
        );
    }

    #[Test]
    public function itExplainsAnOldProjectCopyWithoutClaimingTheFileProducerDidNotRun(): void
    {
        $channel = new FindingChannel('duplication.clone');
        $project = SymbolPath::forProject()->toCanonical();
        $this->writeBaseline([new BaselineEntry(new BaselineIdentity($project, $channel), [40], 1)]);

        $tester = $this->execute(
            [],
            ['--baseline' => $this->baselinePath, '--channel' => $channel->code],
            subjectKey: $project,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('inert: not compared: level-not-declared (subject level is not declared by this channel in this configuration', $tester->getDisplay());
        self::assertStringContainsString('now:           channel duplication.clone reports at file — not at project', $tester->getDisplay());
        self::assertStringNotContainsString('nothing reported', $tester->getDisplay());
        self::assertStringNotContainsString('did not run the rule', $tester->getDisplay());
    }

    /**
     * The legitimate neighbour of the three above: an applicable entry whose
     * members all measure still prints the plain pair.
     */
    #[Test]
    public function itPrintsThePlainPairForAnApplicableEntry(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $this->writeBaseline([new BaselineEntry(self::identity($symbol, self::CCN_CHANNEL), [25.0], 1)]);

        $tester = $this->execute(
            [self::finding($symbol, self::CCN_CHANNEL, 20.0)],
            ['--baseline' => $this->baselinePath],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString("baseline:      accepted 25 (within accepted level)\n    now:           20\n", $tester->getDisplay());
    }

    #[Test]
    public function itPrintsAnIndependentNowLineForEveryBoundary(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $subject = self::subject($symbol)->toCanonical();
        file_put_contents($this->baselinePath, json_encode([
            'version' => 14, 'generated' => '2026-09-01T00:00:00+00:00', 'scope' => ['src'],
            'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
            'entries' => [$subject => [
                ['channel' => self::CCN_CHANNEL, 'magnitudes' => [25]],
                ['channel' => self::CCN_CHANNEL, 'magnitudes' => [30]],
            ]],
        ], \JSON_THROW_ON_ERROR));
        $findings = [self::finding($symbol, self::CCN_CHANNEL, 16), self::finding($symbol, 'code-smell.goto', 1)];
        foreach ([[], ['--baseline' => $this->baselinePath]] as $options) {
            $tester = $this->execute($findings, $options);
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
            self::assertSame(2, substr_count($tester->getDisplay(), '    now:'));
            self::assertStringContainsString('now:           16', $tester->getDisplay());
            self::assertStringContainsString('now:           1 occurrence', $tester->getDisplay());
            self::assertStringContainsString($options === [] ? 'baseline:      (none)' : 'baseline:      not in the baseline', $tester->getDisplay());
            if ($options !== []) {
                self::assertStringContainsString('inert: not compared: duplicate-identity (duplicate identity', $tester->getDisplay());
            }
        }
    }

    #[Test]
    public function itPrintsChannelIdentitiesInOrderRegardlessOfFindingInsertion(): void
    {
        $symbol = SymbolPath::forMethod('App', 'OrderService', 'calculate');
        $channels = ['code-smell.goto', 'code-smell.eval', 'code-smell.empty-catch', 'code-smell.exit'];
        foreach ([$channels, array_reverse($channels)] as $order) {
            $findings = array_map(static fn(string $channel): Finding => self::finding($symbol, $channel, 1), $order);
            $tester = $this->execute($findings);
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
            preg_match_all('/^  Channel: (.+)$/m', $tester->getDisplay(), $matches);
            self::assertSame([
                'code-smell.empty-catch',
                'code-smell.eval',
                'code-smell.exit',
                'code-smell.goto',
            ], $matches[1]);
        }
    }

    /**
     * @param list<Finding> $measured
     * @param array<string, mixed> $options
     * @param array<string, list<ThresholdOverride>> $overrides
     * @param array<string, mixed> $ruleOptions
     * @param ?list<class-string<RuleDefinitionInterface>> $ruleClasses overrides `$registerRules` when a test
     *                                                                  needs one specific rule's options
     */
    private function execute(
        array $measured,
        array $options = [],
        array $overrides = [],
        array $ruleOptions = [],
        bool $registerRules = true,
        ?array $ruleClasses = null,
        ?SymbolPath $symbol = null,
        ?MetricRepositoryInterface $metrics = null,
        ?RunRuleCoverage $coverage = null,
        ?string $subjectKey = null,
    ): CommandTester {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $declarations->declare(self::CBO_CHANNEL, ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Class_));
        $declarations->declare(self::LONG_PARAMETER_LIST_CHANNEL, ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Callable));

        $registry = new RuleOptionsRegistry();
        $configuration = \Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration::fromDocument(\Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture::document([['source' => 'config', 'values' => ['rules' => $ruleOptions]]], \Qualimetrix\Core\Path\AbsolutePath::fromString('/project')));
        $classes = $ruleClasses ?? ($registerRules ? [ComplexityRule::class] : []);
        $metadata = array_map(static fn(string $class): \Qualimetrix\Analysis\Finding\Contract\RuleMetadata => new \Qualimetrix\Analysis\Finding\Contract\RuleMetadata(\Qualimetrix\Analysis\Finding\Contract\Rule\RuleNameReader::read($class), $class::getOptionsClass(), '', [], false), $classes);
        $registry->replace(ResolvedOptionsFixture::ready($configuration, $metadata));

        $command = new BaselineExplainCommand(
            new StubBaselineRun(
                $measured,
                ['src'],
                AbsolutePath::fromString($this->tempDir),
                $overrides,
                metrics: $metrics,
            ),
            new BaselineLoader(new BaselineEntryParser($declarations)),
            new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader(),
            new BoundaryExplanationService(self::producerEdge(), $coverage ?? StubRuleCoverage::everyRuleRan(), $declarations),
            new BaselineConfiguredThresholds(
                self::ruleRegistry($ruleClasses ?? ($registerRules ? [ComplexityRule::class] : [])),
                $registry,
            ),
            $declarations,
        );
        $command->setRefusalPresenter(self::refusalPresenter());

        $tester = new CommandTester($command);
        $tester->execute(
            [
                'subject' => $subjectKey ?? self::subject($symbol ?? SymbolPath::forMethod('App', 'OrderService', 'calculate'))->toCanonical(),
                'paths' => ['src'],
                ...$options,
            ],
            ['capture_stderr_separately' => true],
        );

        return $tester;
    }

    /**
     * The same run, asked about a class-level symbol.
     *
     * @param list<Finding> $measured
     * @param array<string, mixed> $options
     */
    private function executeForClass(array $measured, array $options): CommandTester
    {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $declarations->declare(self::CBO_CHANNEL, ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Class_));

        $command = new BaselineExplainCommand(
            new StubBaselineRun($measured, ['src'], AbsolutePath::fromString($this->tempDir)),
            new BaselineLoader(new BaselineEntryParser($declarations)),
            new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader(),
            new BoundaryExplanationService(self::producerEdge(), StubRuleCoverage::everyRuleRan(), $declarations),
            new BaselineConfiguredThresholds(self::ruleRegistry([]), new RuleOptionsRegistry()),
            $declarations,
        );
        $command->setRefusalPresenter(self::refusalPresenter());

        $tester = new CommandTester($command);
        $tester->execute(
            [
                'subject' => self::subject(SymbolPath::forClass('App', 'OrderService'))->toCanonical(),
                'paths' => ['src'],
                ...$options,
            ],
            ['capture_stderr_separately' => true],
        );

        return $tester;
    }

    /**
     * @param list<class-string<RuleDefinitionInterface>> $classes
     */
    private static function ruleRegistry(array $classes): RuleRegistryInterface
    {
        return new class ($classes) implements RuleRegistryInterface {
            /**
             * @param list<class-string<RuleDefinitionInterface>> $classes
             */
            public function __construct(private readonly array $classes) {}

            public function getClasses(): array
            {
                return $this->classes;
            }

            public function getAllCliAliases(): array
            {
                return [];
            }
        };
    }

    private static function refusalPresenter(): RefusalPresenter
    {
        return new RefusalPresenter(new ErrorStream());
    }

    /**
     * @param list<BaselineEntry> $entries
     */
    private function writeBaseline(array $entries): void
    {
        (new BaselineWriter())->write(
            new Baseline(generated: (new FixedClock())->now(), scope: ['src'], entries: $entries, exclusions: self::fixtureExclusions()),
            \Qualimetrix\Core\FileTarget\Resolution\TargetPath::resolve($this->baselinePath),
            AbsolutePath::fromString($this->tempDir),
        );
    }

    private static function identity(SymbolPath $symbol, string $channelKey): BaselineIdentity
    {
        return new BaselineIdentity(self::subject($symbol)->toCanonical(), new FindingChannel($channelKey));
    }

    private static function finding(SymbolPath $symbol, string $channelKey, float $magnitude): Finding
    {
        $channel = new FindingChannel($channelKey);

        return new Finding(
            location: new Location(RelativePath::fromString(self::SYMBOL_FILE), 12),
            subject: self::subject($symbol),
            symbolPath: $symbol,
            ruleName: $channel->code,
            code: $channel->code,
            message: 'finding',
            severity: Severity::Warning,
            metricValue: $magnitude,
        );
    }

    private static function subject(SymbolPath $symbol): MetricSubject
    {
        return MetricSubject::declaration(
            DeclarationPath::of($symbol, RelativePath::fromString(self::SYMBOL_FILE), DeclarationOrdinal::fromRank(0)),
        );
    }

    /**
     * A channel-to-producer edge for the fixtures below: the channel's own name,
     * minus a trailing level segment where it carries one. That is exactly the
     * relation the retired left half of a channel key encoded, so a fixture
     * naming `complexity.ccn` still resolves to the rule a
     * `@qmx-threshold complexity.ccn` addresses.
     */
    private static function producerEdge(): ChannelIdentityInterface
    {
        $identity = self::createStub(ChannelIdentityInterface::class);
        $identity->method('producerOf')->willReturnCallback(static function (string $code): string {
            $lastDot = strrpos($code, '.');

            return $lastDot !== false && SymbolLevel::tryFrom(substr($code, $lastDot + 1)) !== null
                ? substr($code, 0, $lastDot)
                : $code;
        });

        return $identity;
    }

    private static function fixtureExclusions(): \Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions
    {
        return new \Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions(
            [],
            \Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy::Exclude,
        );
    }
}
