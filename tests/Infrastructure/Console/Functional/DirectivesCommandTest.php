<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveEffect;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveSite;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveVerdict;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditInterface;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditReport;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectiveAuditPresenter;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The command over real trees, through the production container.
 *
 * Every case here is a fixture written to disk and audited, because the thing
 * under test is what a run answers, and a hand-built report would only prove
 * that the renderer renders what it is handed.
 */
#[Group('integration')]
#[CoversClass(DirectivesCommand::class)]
#[CoversClass(DirectiveAuditPresenter::class)]
final class DirectivesCommandTest extends TestCase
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
    /**
     * The fixtures below are one class each, and a lone class is the whole
     * graph: `coupling.class-rank` reports every one of them. Narrowing here
     * rather than asserting around the noise keeps each case about the
     * directive it was written for.
     */
    private const string WITHOUT_COUPLING = "disabled_rules: ['coupling.*']\n";

    /**
     * The duplication-ban fixtures build a class long enough to cross the
     * duplication floor, which also moves the maintainability and computed
     * health channels — disabled here so a case about one channel is not
     * read against noise from three others.
     */
    private const string WITHOUT_COUPLING_HEALTH_AND_MAINTAINABILITY =
        "disabled_rules: ['coupling.*', 'health.*', 'maintainability.*']\n";

    private string $tempDir;

    /** @var list<string> */
    private array $cacheDirectories = [];

    protected function setUp(): void
    {
        // `uniqid()` is unique within a process and not between them, and
        // this path leaves the tree, so the probe stand's clone does not
        // isolate it: two concurrent runs of this case landed in one
        // directory and each refused to write the other's baseline.
        $this->tempDir = sys_get_temp_dir()
            . '/qmx-directives-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0o755, true);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->tempDir);
        foreach ($this->cacheDirectories as $directory) {
            self::removeDirectory($directory);
        }
        $this->cacheDirectories = [];
    }

    #[Test]
    #[DataProvider('unrelatedRemovedFiles')]
    public function itJudgesADeadNocDirectiveInsideTheSelectedUniverse(string $removal): void
    {
        $this->writeSource('Kept.php', "<?php\n// @qmx-ignore-file design.noc -- no child exists in this universe\nnamespace Fixture;\nclass Kept {}\n");
        $this->writeSource('Removed.php', "<?php\n" . ($removal === 'generated' ? '/** @generated */' : '') . "\nnamespace Other;\nclass Removed {}\n");
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}');
        $config = $this->writeConfig(($removal === 'excluded' ? "exclude: [{exact: src/Removed.php}]\n" : '')
            . "fail_on: warning\nrules:\n  annotation.directive:\n    unused-directive-severity: warning\n");
        $options = ['paths' => [$this->tempDir . '/src'], '--config' => $config, '--only-rule' => ['design.noc', 'annotation.unused-directive']];
        $check = $this->runCheck($options);
        self::assertSame(1, $check->getStatusCode(), $check->getDisplay());
        self::assertStringContainsString('annotation.unused-directive', $check->getDisplay());
        $audit = $this->audit($options);
        self::assertSame(2, $audit->getStatusCode(), $audit->getDisplay());
        self::assertStringContainsString('inert', $audit->getDisplay());
    }

    /** @return iterable<string, array{string}> */
    public static function unrelatedRemovedFiles(): iterable
    {
        yield 'generated' => ['generated'];
        yield 'excluded' => ['excluded'];
    }

    #[Test]
    public function itDoesNotFailAWarningGateForANocDirectiveOnASelectedParent(): void
    {
        $this->writeSource('Parent.php', <<<'SOURCE'
            <?php
            // @qmx-ignore-file design.noc -- child lies outside this selection
            namespace Fixture;
            class ParentClass {}
            SOURCE);
        $this->writeSource('Child.php', <<<'SOURCE'
            <?php
            namespace Fixture;
            class ChildClass extends ParentClass {}
            SOURCE);
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}');
        $config = $this->writeConfig("fail_on: warning\nrules:\n  annotation.directive:\n    unused-directive-severity: warning\n");

        $tester = $this->runCheck([
            'paths' => [$this->tempDir . '/src/Parent.php'],
            '--config' => $config,
            '--only-rule' => ['design.noc', 'annotation.unused-directive'],
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringNotContainsString('annotation.unused-directive', $tester->getDisplay());
    }

    #[Test]
    public function itExplainsAnUnmeasuredNocDirectiveOnASelectedParent(): void
    {
        $this->writeSource('Parent.php', <<<'SOURCE'
            <?php
            // @qmx-ignore-file design.noc -- child lies outside this selection
            namespace Fixture;
            class ParentClass {}
            SOURCE);
        $this->writeSource('Child.php', <<<'SOURCE'
            <?php
            namespace Fixture;
            class ChildClass extends ParentClass {}
            SOURCE);
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}');

        $tester = $this->audit([
            'paths' => [$this->tempDir . '/src/Parent.php'],
            '--only-rule' => ['design.noc'],
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertStringContainsString(
            'unmeasured: the selected run cannot establish absence for the addressed channel.',
            $tester->getDisplay(),
        );
    }

    #[Test]
    public function itExitsCleanWhenEveryDirectiveStillDoesSomething(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('effective: removing it changes what the rules produce.', $tester->getDisplay());
    }

    #[Test]
    public function itPrintsTheDocsPointerInTextOutput(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertStringContainsString(ProductIdentity::pointerText(), $tester->getDisplay());
    }

    #[Test]
    public function itOmitsTheDocsPointerFromJsonOutput(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--format' => 'json']);

        $output = $tester->getDisplay();
        self::assertStringNotContainsString('Manual:', $output);
        json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function itExitsTwoOnAnInertDirective(): void
    {
        $this->writeSource('Dead.php', self::sevenParameterMethod(
            '@qmx-threshold complexity.ccn warning=50 error=80 — dead',
        ));

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('inert: looser than the limit in force without it, and no finding needs it.', $tester->getDisplay());
    }

    /**
     * A directive that applied and moved only the boundary is not debt: it is a
     * statement a person has to read. Nothing here may push the exit code.
     */
    #[Test]
    public function itExitsCleanWhenTheOnlyFindingIsAnAppliedBoundaryThatMovedNothingElse(): void
    {
        $this->writeSource('Overrun.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=5 error=7 — still an error at seven',
        ));

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        $display = $tester->getDisplay();
        self::assertStringContainsString('applied; nothing moved except the boundary it prints.', $display);
        self::assertStringContainsString('Whether that is a promise unkept or a boundary deliberately tightened', $display);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    /** The absence of an answer is not a debt, and must not be reported as one. */
    #[Test]
    public function itReportsAnEmptyWildcardSuppressionAsInert(): void
    {
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}');
        $this->writeSource('Unmeasured.php', <<<'SOURCE'
            <?php

            namespace Fixture;

            final class Unmeasured
            {
                /** @qmx-ignore * — no rule filter at all */
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE);

        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--format' => 'json']);

        $report = self::decode($tester->getDisplay());
        self::assertSame(1, $report['summary']['inert']);
        self::assertNull($report['directives'][0]['reason']);
        self::assertSame(2, $tester->getStatusCode());
    }

    /**
     * The half of the subject nothing else here covers: a suppression that
     * actually silenced something. Without it the whole file passes even if
     * every `@qmx-ignore` in the world were reported inert.
     */
    #[Test]
    public function itCallsASuppressionEffectiveWhenItSilencedAFinding(): void
    {
        $this->writeSource('Silenced.php', self::sevenParameterMethod(
            '@qmx-ignore code-smell.long-parameter-list — silences the seven parameters below',
        ));

        $report = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--format' => 'json',
        ])->getDisplay());

        self::assertSame('effective', $report['directives'][0]['effect']);
        self::assertSame(1, $report['summary']['effective']);
    }

    /**
     * Where the addressed rule publishes no boundary, an inert verdict cannot
     * be told from a boundary the value had already passed. Printing it is
     * honest; exiting 2 on it would demand the author act on a question the
     * report says was never asked.
     */
    #[Test]
    public function itDoesNotFailOnAnInertVerdictWhoseBoundaryWasNotObservable(): void
    {
        $report = new DirectiveAuditReport(
            [new DirectiveVerdict(
                site: new DirectiveSite(RelativePath::fromString('src/Foo.php'), 7, 'threshold', 'design.god-class', position: null),
                effect: DirectiveEffect::Inert,
                boundaryObservable: false,
            )],
            new AnalysisCoverage([RelativePath::fromString('src/Foo.php')], [], []),
            1,
            self::measuredScope(),
        );

        self::assertSame(Command::SUCCESS, self::exitCodeFor($report));

        $observable = new DirectiveAuditReport(
            [new DirectiveVerdict(
                site: new DirectiveSite(RelativePath::fromString('src/Foo.php'), 7, 'threshold', 'complexity.ccn', position: null),
                effect: DirectiveEffect::Inert,
            )],
            new AnalysisCoverage([RelativePath::fromString('src/Foo.php')], [], []),
            1,
            self::measuredScope(),
        );

        self::assertSame(2, self::exitCodeFor($observable));
    }

    /**
     * A configuration validator's channels are exempt from annotation
     * suppression by the kind of thing they are — no run and no configuration
     * lets a directive silence one. Reporting such a directive as effective
     * tells the author to keep an annotation that provably cannot work.
     *
     * All three are asked, each through a directive that actually produces it:
     * the exemption is declared per channel, so a regression that reinstates
     * suppression for one of them leaves the other two answering correctly.
     * The verdict is half the claim — the finding the directive claimed to
     * silence has to be in the report for `inert` to mean "the suppression
     * failed" rather than "the channel never fired".
     */
    #[Test]
    #[DataProvider('provideConfigurationErrorChannels')]
    public function itDoesNotCallASuppressionOfAConfigurationErrorEffective(
        string $channel,
        string $producer,
    ): void {
        $this->writeSource('Unsuppressable.php', \sprintf(<<<'SOURCE'
            <?php
            /** @qmx-ignore-file %s — claims to silence the error below */

            namespace Fixture;

            final class Unsuppressable
            {
                /** %s */
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE, $channel, $producer));

        $config = $this->writeConfig(self::WITHOUT_COUPLING);

        $report = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ])->getDisplay());

        $byTarget = [];
        foreach ($report['directives'] as $directive) {
            $byTarget[$directive['target']] = $directive['effect'];
        }

        self::assertSame('inert', $byTarget[$channel]);

        $reported = self::decode($this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ])->getDisplay())['violations'];

        self::assertContains($channel, array_column($reported, 'channel'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideConfigurationErrorChannels(): iterable
    {
        yield 'an unresolvable name' => [
            'annotation.unresolved-directive',
            '@qmx-ignore no.such.rule — an unresolvable name',
        ];
        yield 'a rule that declares no override support' => [
            'annotation.unsupported-threshold',
            '@qmx-threshold annotation.directive warning=1 — a rule that supports no override',
        ];
        yield 'an unparsable payload' => [
            'annotation.invalid-threshold',
            '@qmx-threshold complexity.ccn warning=abc — an unparsable payload',
        ];
    }

    /**
     * The channel that reports what a directive did is the one channel a
     * directive may not address. Twelve authored forms reach it — three tags
     * against the exact name, the exact name at the level it reports at, the
     * group that covers it, and that group at the same level — and each is
     * refused where it was written.
     *
     * Both commands are asked about the same fixture, and that is the point of
     * the case rather than a convenience: a form `check` refuses and
     * `directives` still judges would print two complaints about one authored
     * line, which is the shape this ban was written to avoid. The refusal
     * naming the **channel** matters for a reachable group form, whose text does not
     * contain it.
     */
    #[Test]
    #[DataProvider('provideFormsThatReachTheBannedChannel')]
    public function itRefusesEveryDirectiveFormThatReachesTheBannedChannel(string $tag, string $target, ?string $reachRefusal): void
    {
        [$source, $line] = self::directiveFixture($tag, $target);
        $this->writeSource('Banned.php', $source);
        $config = $this->writeConfig(self::WITHOUT_COUPLING);

        $check = $this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ]);
        $report = self::decode($check->getDisplay());

        self::assertSame(2, $check->getStatusCode(), $check->getDisplay());
        self::assertCount(1, $report['violations']);
        self::assertSame('annotation.unresolved-directive', $report['violations'][0]['channel']);
        self::assertSame($line, $report['violations'][0]['line']);
        if ($reachRefusal !== null) {
            self::assertSame($reachRefusal, $report['violations'][0]['message']);
        } else {
            self::assertStringContainsString('annotation.unused-directive', $report['violations'][0]['message']);
            self::assertStringContainsString('which no directive may silence', $report['violations'][0]['message']);
        }

        $audit = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ]);
        $verdicts = self::decode($audit->getDisplay())['directives'];

        self::assertCount(1, $verdicts);
        self::assertSame('refused', $verdicts[0]['effect']);
        self::assertNull($verdicts[0]['reason']);
        self::assertCount(1, $verdicts[0]['refusals']);
        self::assertSame('annotation.unresolved-directive', $verdicts[0]['refusals'][0]['channel']);
        self::assertSame(2, $audit->getStatusCode(), $audit->getDisplay());
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function provideFormsThatReachTheBannedChannel(): iterable
    {
        foreach (['file', 'next-line', 'symbol'] as $tag) {
            foreach ([
                'the exact name' => 'annotation.unused-directive',
                'the exact name at file level' => 'annotation.unused-directive:file',
                'a group that covers it' => 'annotation.*',
                'that group at file level' => 'annotation.*:file',
            ] as $shape => $target) {
                $reachRefusal = $tag === 'symbol' && str_ends_with($target, ':file')
                    ? \sprintf(
                        'Suppression "%s" asks for a level that is not reachable from method trivial;'
                        . ' move it to a declaration at that level or remove the level suffix.',
                        $target,
                    )
                    : null;

                yield $tag . ', ' . $shape => [$tag, $target, $reachRefusal];
            }
        }
    }

    /**
     * The ban is asked after the `channel:level` grammar, and an author who
     * wrote a level the channel never reports at must read about the level.
     * Asked first, the ban would answer a different mistake than the one made
     * — and the only observation that separates the two orders is this text.
     *
     * The group form is asked too, and not as a variation: it is the form the
     * ban swallows whole, since expanding `annotation.*` reaches the banned
     * channel. Only the exact form was covered, so an order that held for one
     * spelling and not the other would have gone unread.
     */
    #[Test]
    #[DataProvider('provideImpossiblePairsThatCoverTheBannedChannel')]
    public function itAnswersAnImpossiblePairAboutTheLevelRatherThanTheBan(
        string $target,
        string $expected,
    ): void {
        [$source] = self::directiveFixture('file', $target);
        $this->writeSource('Pair.php', $source);

        $report = self::decode($this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->writeConfig(self::WITHOUT_COUPLING),
            '--format' => 'json',
        ])->getDisplay());

        self::assertCount(1, $report['violations']);
        self::assertStringContainsString($expected, $report['violations'][0]['message']);
        self::assertStringNotContainsString('no directive may silence', $report['violations'][0]['message']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideImpossiblePairsThatCoverTheBannedChannel(): iterable
    {
        yield 'the exact name' => [
            'annotation.unused-directive:class',
            'it does not report at level "class"',
        ];
        yield 'a group that covers it' => [
            'annotation.*:class',
            'none of them reports at level "class"',
        ];
    }

    /**
     * A directive with no rule filter names no channel, so there is nothing to
     * refuse — and it no longer silences the banned channel either. The bare
     * file tag and the stale tag below it are both inert; each returns its
     * own unused-directive finding, and neither is counted as suppressed.
     */
    #[Test]
    public function itNoLongerLetsAFormWithoutARuleFilterSilenceTheBannedChannel(): void
    {
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}');
        $this->writeSource('NoFilter.php', <<<'SOURCE'
            <?php
            // @qmx-ignore-file -- whatever is here

            namespace Fixture;

            final class NoFilter
            {
                /** @qmx-ignore complexity.ccn -- stale: a straight line reaches no boundary */
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE);

        $config = $this->writeConfig(self::WITHOUT_COUPLING
            . "rules:\n  annotation.directive:\n    unused-directive-severity: info\n");

        $report = self::decode($this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ])->getDisplay());

        self::assertCount(2, $report['violations']);
        $byLine = [];
        foreach ($report['violations'] as $violation) {
            $byLine[$violation['line']] = $violation;
        }
        self::assertSame([2, 8], array_keys($byLine));
        self::assertSame('annotation.unused-directive', $byLine[2]['channel']);
        self::assertSame('info', $byLine[2]['severity']);
        self::assertSame('annotation.unused-directive', $byLine[8]['channel']);
        self::assertSame(8, $byLine[8]['line']);
        self::assertSame('info', $byLine[8]['severity']);

        $suppressed = self::decode($this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'suppressed',
            '--show-suppressed' => true,
        ])->getDisplay());

        self::assertSame(0, $suppressed['byMechanism']['suppression']);
        self::assertSame([], $suppressed['suppressed']);

        $verdicts = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ])->getDisplay())['directives'];

        $byLine = [];
        foreach ($verdicts as $verdict) {
            $byLine[$verdict['line']] = $verdict['effect'] . ' / ' . ($verdict['reason'] ?? '');
        }

        self::assertSame(
            [2 => 'inert / ', 8 => 'inert / '],
            $byLine,
        );
    }

    /**
     * A refusal answers one authored line and leaves the rest of the file
     * alone. Every refusal case is a fixture with one directive in it, so a
     * refusal that consumed the file's other verdicts — or that pushed its own
     * complaint onto someone else's line — would have read as correct.
     */
    #[Test]
    public function itRefusesOneDirectiveWithoutTouchingAnotherStaleOneBesideIt(): void
    {
        $this->writeSource('Both.php', <<<'SOURCE'
            <?php
            // @qmx-ignore-file annotation.unused-directive -- refused

            namespace Fixture;

            final class Both
            {
                /** @qmx-ignore complexity.ccn -- stale: a straight line reaches no boundary */
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE);

        $config = $this->writeConfig(self::WITHOUT_COUPLING);

        $check = $this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ]);
        $violations = self::decode($check->getDisplay())['violations'];

        self::assertSame(2, $check->getStatusCode(), $check->getDisplay());
        self::assertCount(2, $violations);

        $byLine = [];
        foreach ($violations as $violation) {
            $byLine[$violation['line']] = $violation['channel'];
        }

        self::assertSame(
            [2 => 'annotation.unresolved-directive', 8 => 'annotation.unused-directive'],
            $byLine,
        );
        self::assertStringContainsString(
            'which no directive may silence',
            (string) $violations[array_search(2, array_column($violations, 'line'), true)]['message'],
        );

        $audit = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ]);
        $verdicts = self::decode($audit->getDisplay())['directives'];

        $byVerdictLine = [];
        foreach ($verdicts as $verdict) {
            $byVerdictLine[$verdict['line']] = $verdict['effect'] . ' / ' . ($verdict['reason'] ?? '');
        }

        self::assertSame(
            [2 => 'refused / ', 8 => 'inert / '],
            $byVerdictLine,
        );
        self::assertSame(2, $audit->getStatusCode(), $audit->getDisplay());
    }

    /**
     * The ban withdraws one mechanism from the channel and grants it no
     * exemption from any other. A finding on it is ordinary debt: the path
     * exclusions drop it and a baseline accepts it, exactly as before.
     *
     * The configuration errors are the precedent this case rules out. Those
     * are lifted out of the pipeline before the suppression stage and rejoin
     * the report at the very end, and reinstating that arrangement here would
     * silently take the channel out of both `suppress_paths` and the ratchet.
     */
    #[Test]
    public function itLeavesTheBannedChannelInsideEveryStageAfterSuppression(): void
    {
        $this->writeSource('Debt.php', <<<'SOURCE'
            <?php

            namespace Fixture;

            final class Debt
            {
                /** @qmx-ignore complexity.ccn -- stale: a straight line reaches no boundary */
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE);

        $excluded = self::decode($this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->writeConfig(
                self::WITHOUT_COUPLING . "suppress_paths: [{regex: '.*Debt\\.php'}]\n",
            ),
            '--format' => 'json',
        ])->getDisplay());

        self::assertSame([], $excluded['violations']);

        $baseline = $this->tempDir . '/baseline.json';
        $config = $this->writeConfig(self::WITHOUT_COUPLING);
        $container = self::container();
        $generate = $container->get(BaselineGenerateCommand::class);
        self::assertInstanceOf(BaselineGenerateCommand::class, $generate);

        $generator = new CommandTester($generate);
        $this->executeInFixture($generator, [
            'baseline' => $baseline,
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
        ]);
        self::assertSame(0, $generator->getStatusCode(), $generator->getDisplay());

        $captured = json_decode((string) file_get_contents($baseline), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($captured);
        self::assertStringContainsString('annotation.unused-directive', (string) file_get_contents($baseline));

        $accepted = $this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--baseline' => $baseline,
            '--format' => 'json',
        ]);

        self::assertSame([], self::decode($accepted->getDisplay())['violations']);
    }

    /**
     * One fixture, three lines, thirteen characters of difference: the tag.
     *
     * @return array{string, int} the source and the line the directive sits on
     */
    private static function directiveFixture(string $tag, string $target): array
    {
        $body = <<<SOURCE
            <?php
            %s
            namespace Fixture;

            final class Banned
            {
            %s
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE;

        return match ($tag) {
            'file' => [\sprintf($body, "// @qmx-ignore-file {$target} -- tested\n", ''), 2],
            'next-line' => [\sprintf($body, '', "    // @qmx-ignore-next-line {$target} -- tested"), 7],
            'symbol' => [\sprintf($body, '', "    /** @qmx-ignore {$target} -- tested */"), 7],
            default => throw new LogicException('unknown tag ' . $tag),
        };
    }

    /**
     * `duplication.clone` reports one finding on each copy of a duplicate
     * block, each copy under its file aggregate
     * ({@see \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule::channelDeclarations()}
     * declares {@see \Qualimetrix\Core\Symbol\SymbolLevel::File}).
     * A symbol directive binds to the declaration it decorates, never the
     * file aggregate; a file or next-line directive would
     * silence the copy it is written beside while the other copy still
     * reports the block. {@see DirectiveChannelBan} refuses every reachable form where
     * it is written; an unreachable explicit symbol level is refused earlier. Both `check` and `directives` are asked about the same
     * fixture so a form one command refused and the other still judged would
     * be caught here.
     *
     * No directive suppresses the channel ({@see DirectiveChannelBan::covers()}
     * short-circuits {@see SuppressionFilter::applies()} for it), so both
     * copies stay in the report beside the refusal — three violations.
     */
    #[Test]
    #[DataProvider('provideFormsThatReachTheDuplicationBan')]
    public function itRefusesEveryDirectiveFormThatReachesTheDuplicationBan(string $tag, string $target, ?string $reachRefusal): void
    {
        [$sourceA, $sourceB, $line] = self::duplicationDirectiveFixture($tag, $target);
        $this->writeSource('DupA.php', $sourceA);
        $this->writeSource('DupB.php', $sourceB);
        $config = $this->writeConfig(self::WITHOUT_COUPLING_HEALTH_AND_MAINTAINABILITY);

        $check = $this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ]);
        $report = self::decode($check->getDisplay());

        self::assertSame(2, $check->getStatusCode(), $check->getDisplay());
        self::assertCount(3, $report['violations'], $check->getDisplay());

        $byChannel = [];
        $copies = [];
        foreach ($report['violations'] as $violation) {
            $byChannel[(string) $violation['channel']] = $violation;

            if ($violation['channel'] === 'duplication.clone') {
                $copies[] = basename((string) $violation['file']);
            }
        }

        self::assertArrayHasKey('annotation.unresolved-directive', $byChannel);
        sort($copies);
        self::assertSame(['DupA.php', 'DupB.php'], $copies);
        self::assertSame($line, $byChannel['annotation.unresolved-directive']['line']);
        self::assertStringContainsString(
            'duplication.clone',
            $byChannel['annotation.unresolved-directive']['message'],
        );
        if ($reachRefusal !== null) {
            self::assertSame($reachRefusal, $byChannel['annotation.unresolved-directive']['message']);
        } else {
            self::assertStringContainsString(
                'Disable the rule instead',
                $byChannel['annotation.unresolved-directive']['message'],
            );
        }

        $audit = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ]);
        $verdicts = self::decode($audit->getDisplay())['directives'];

        self::assertCount(1, $verdicts);
        self::assertSame('refused', $verdicts[0]['effect']);
        self::assertNull($verdicts[0]['reason']);
        self::assertCount(1, $verdicts[0]['refusals']);
        self::assertSame('annotation.unresolved-directive', $verdicts[0]['refusals'][0]['channel']);
        self::assertSame(2, $audit->getStatusCode(), $audit->getDisplay());
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function provideFormsThatReachTheDuplicationBan(): iterable
    {
        foreach (['file', 'next-line', 'symbol'] as $tag) {
            foreach ([
                'the exact name' => 'duplication.clone',
                'the exact name at file level' => 'duplication.clone:file',
                'a group that covers it' => 'duplication.*',
            ] as $shape => $target) {
                $reachRefusal = $tag === 'symbol' && $target === 'duplication.clone:file'
                    ? \sprintf(
                        'Suppression "%s" asks for a level that is not reachable from method work;'
                        . ' move it to a declaration at that level or remove the level suffix.',
                        $target,
                    )
                    : null;

                yield $tag . ', ' . $shape => [$tag, $target, $reachRefusal];
            }
        }
    }

    /**
     * A directive on the copy that sorts second is refused like one on the
     * first: it is reported as a refusal where it is written, never judged
     * for suppression and never left to read as
     * `annotation.unused-directive`, the answer it got when the channel's one
     * finding sat on the first copy only.
     */
    #[Test]
    public function itNoLongerLetsTheNonPrimaryCopyProduceAnUnusedDirectiveInstead(): void
    {
        [$bodyA, $bodyB] = self::duplicationBodies();
        $this->writeSource('DupA.php', $bodyA);
        $this->writeSource(
            'DupB.php',
            "<?php\n// @qmx-ignore-file duplication.clone -- was silently inert on this copy pre-ban\n\n"
                . self::stripPhpTag($bodyB),
        );
        $config = $this->writeConfig(self::WITHOUT_COUPLING_HEALTH_AND_MAINTAINABILITY);

        $report = self::decode($this->runCheck([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ])->getDisplay());

        $channels = array_column($report['violations'], 'channel');

        self::assertNotContains(
            'annotation.unused-directive',
            $channels,
            'The directive must be refused, never silently swallowed as unused: '
                . json_encode($report['violations'], \JSON_PRETTY_PRINT),
        );
        self::assertContains('annotation.unresolved-directive', $channels);
    }

    #[Test]
    public function itKeepsFileOwnedUnusedDirectivesUnderBroadNamespaceExclusions(): void
    {
        mkdir($this->tempDir . '/src/Shop');
        $this->writeSource('Shop/X.php', "<?php\n// @qmx-ignore-file code-smell.eval -- unused\nnamespace Shop;\nfinal class X {}\n");
        $this->writeSource('plain.php', "<?php\n// @qmx-ignore-file code-smell.eval -- unused\nfunction plain(): void {}\n");

        foreach (['.*', '^(?!Shop).*'] as $expression) {
            $config = $this->writeConfig(self::WITHOUT_COUPLING
                . "suppress_namespaces: [{regex: '" . $expression . "'}]\n");
            $check = $this->runCheck([
                'paths' => [$this->tempDir . '/src'],
                '--config' => $config,
                '--format' => 'json',
            ]);
            $report = self::decode($check->getDisplay());
            $unused = array_values(array_filter(
                $report['violations'],
                static fn(array $violation): bool => $violation['channel'] === 'annotation.unused-directive',
            ));

            $files = array_map(static fn(array $violation): string => (string) $violation['file'], $unused);
            sort($files);
            self::assertSame(['src/Shop/X.php', 'src/plain.php'], $files, $check->getDisplay());
        }
    }

    /**
     * One fixture pair whose bodies are identical apart from the class name,
     * long enough to cross {@see \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions}'s
     * default `min_lines`/`min_tokens` floor and short enough to stay under
     * the maintainability/health thresholds this suite disables anyway — kept
     * small so a future threshold change cannot silently reintroduce that
     * noise. The directive is authored on the first file only, in each of the
     * three physical forms; the line is read back off the built source rather
     * than hand-counted, so a change to the template cannot silently drift
     * from the assertion.
     *
     * @return array{string, string, int} the two sources and the line the
     *                                    directive sits on in the first
     */
    private static function duplicationDirectiveFixture(string $tag, string $target): array
    {
        [$bodyA, $bodyB] = self::duplicationBodies();

        [$needle, $sourceA] = match ($tag) {
            'file' => [
                '@qmx-ignore-file',
                "<?php\n// @qmx-ignore-file {$target} -- tested\n\n" . self::stripPhpTag($bodyA),
            ],
            'next-line' => [
                '@qmx-ignore-next-line',
                str_replace(
                    '    public function work(',
                    "    // @qmx-ignore-next-line {$target} -- tested\n    public function work(",
                    $bodyA,
                ),
            ],
            'symbol' => [
                '@qmx-ignore ',
                str_replace(
                    '    public function work(',
                    "    /** @qmx-ignore {$target} -- tested */\n    public function work(",
                    $bodyA,
                ),
            ],
            default => throw new LogicException('unknown tag ' . $tag),
        };

        $line = substr_count(substr($sourceA, 0, (int) strpos($sourceA, $needle)), "\n") + 1;

        return [$sourceA, $bodyB, $line];
    }

    /**
     * Thirty three-line statements: comfortably above
     * {@see \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions}'s
     * default 5-line/70-token floor, and short enough that the resulting
     * class stays out of the maintainability/health warnings a longer body
     * measurably triggers (checked empirically while writing this fixture).
     *
     * @return array{string, string}
     */
    private static function duplicationBodies(): array
    {
        $block = '';
        for ($i = 1; $i <= 10; ++$i) {
            $block .= "        \$sum += {$i};\n        \$sum -= {$i};\n        \$sum *= 2;\n";
        }

        $template = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture;\n\nfinal class %s\n{\n"
            . "    public function work(int \$x): int\n    {\n        \$sum = 0;\n%s        return \$sum;\n    }\n}\n";

        return [
            \sprintf($template, 'DupA', $block),
            \sprintf($template, 'DupB', $block),
        ];
    }

    private static function stripPhpTag(string $source): string
    {
        return str_starts_with($source, "<?php\n") ? substr($source, \strlen("<?php\n")) : $source;
    }

    /**
     * `@generated` files are discovered and then skipped. With no failures, a
     * generated-only run is an intentionally empty measurement: the audit
     * succeeds and explains why no directive was judged.
     */
    #[Test]
    public function itReportsAnIntentionallyEmptyGeneratedScope(): void
    {
        $this->writeSource('Generated.php', <<<'SOURCE'
            <?php

            /** @generated by a fixture */

            namespace Fixture;

            final class Generated
            {
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE);

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('intentionally excluded as generated', $tester->getDisplay());

        $json = self::decode($this->audit(['paths' => [$this->tempDir . '/src'], '--format' => 'json'])->getDisplay());
        self::assertSame(0, $json['exit_code']);
        self::assertStringContainsString('intentionally excluded as generated', $json['scope']['note']);
    }

    #[Test]
    public function itPrioritizesFailureOverAnExcludedNamedPath(): void
    {
        $this->writeSource('Legacy.php', '<?php final class Legacy {}');
        $this->writeSource('Broken.php', '<?php final class Broken {');
        $config = $this->writeConfig("exclude:\n  - exact: src/Legacy.php\n");

        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--config' => $config, '--format' => 'json']);
        $payload = self::decode($tester->getDisplay());

        self::assertSame(4, $tester->getStatusCode());
        self::assertSame(4, $payload['exit_code']);
        self::assertFalse($payload['scope']['complete']);
        self::assertSame(0, $payload['scope']['analyzed_files']);
        self::assertSame(1, $payload['scope']['failed_files']);

        $check = $this->runCheck(['paths' => [$this->tempDir . '/src'], '--config' => $config, '--format' => 'json']);
        self::assertSame(4, $check->getStatusCode());
        self::assertFalse(self::decode($check->getDisplay())['coverage']['complete']);
        self::assertNull(self::decode($check->getDisplay())['health']);
    }

    #[Test]
    public function itNamesMeasuredCountsForExcludedGeneratedAndEmptyEntries(): void
    {
        $this->writeSource('Legacy.php', '<?php final class Legacy {}');
        $this->writeSource('Generated.php', "<?php\n/** @generated */\nfinal class Generated {}\n");
        mkdir($this->tempDir . '/src/Empty');
        $config = $this->writeConfig("exclude:\n  - exact: src/Legacy.php\n");

        $tester = $this->audit(['paths' => [$this->tempDir . '/src/Legacy.php', $this->tempDir . '/src/Generated.php', $this->tempDir . '/src/Empty'], '--config' => $config, '--format' => 'json']);
        $payload = self::decode($tester->getDisplay());

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('1 named path(s) left out by exclude patterns, 1 PHP file(s) excluded as generated', $payload['scope']['note']);
        self::assertStringNotContainsString('every named path', $payload['scope']['note']);
    }

    /** The audit computes no configured values, so it cannot claim the judgement `check` makes under an exclude. */
    #[Test]
    public function itKeepsNamingTheNamespaceChannelUnjudgedUnderAnExclude(): void
    {
        $this->writeSource('Kept.php', "<?php\nnamespace Fixture;\nclass Kept {}\n");
        $this->writeSource('Removed.php', "<?php\nnamespace Fixture\\Removed;\nclass Removed {}\n");
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Fixture\\\\":"src/"}}}');
        $config = $this->writeConfig("exclude: [{exact: src/Removed.php}]\nsuppress_namespaces: [{exact: 'Fixture\\Gone'}]\n");

        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--config' => $config, '--format' => 'json']);
        $payload = self::decode($tester->getDisplay());

        self::assertContains('suppression.unmatched-namespace', $payload['scope']['project_scope']['unjudgedChannels']);
        self::assertSame([], $payload['scope']['project_scope']['unjudgedValues']);
    }

    /** A run that measured nothing has no standing to call a tree clean. */
    #[Test]
    public function itRefusesAScopeThatAnalysedNoFiles(): void
    {
        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertSame(3, $tester->getStatusCode());
        self::assertStringContainsString('analysed no PHP files', $tester->getErrorOutput());
    }

    /**
     * A path that never existed is a distinct refusal from a scope that
     * existed but analysed nothing (the case directly above): the preflight
     * ({@see \Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight::refuseMissingPaths()},
     * shared with `check`) rejects it before any discovery or measurement
     * runs, and this command has no test pinning that it inherits the check.
     */
    #[Test]
    public function itRefusesANonExistentPath(): void
    {
        $tester = $this->audit(['paths' => [$this->tempDir . '/no-such-directory']]);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString(
            "path '" . $this->tempDir . "/no-such-directory' does not exist",
            $tester->getErrorOutput(),
        );
    }

    /** A path the configuration file wrote is fixed in that file, and the refusal says so. */
    #[Test]
    public function itNamesTheFileThatWroteANonExistentPath(): void
    {
        $config = $this->writeConfig("paths: [no-such-directory]\n");
        $tester = $this->audit(['--config' => $config, '--format' => 'json']);

        self::assertSame(3, $tester->getStatusCode());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertSame([['kind' => 'file', 'name' => $config, 'imported_by' => null]], $envelope['source']);
    }

    /**
     * A run that could not read part of the tree has not earned the right to
     * call anything dead — even when it did find something inert in the part it
     * could read.
     */
    #[Test]
    public function itExitsFourWhenTheRunCouldNotParsePartOfTheTree(): void
    {
        $this->writeSource('Dead.php', self::sevenParameterMethod(
            '@qmx-threshold complexity.ccn warning=50 error=80 — dead',
        ));
        file_put_contents($this->tempDir . '/src/Broken.php', "<?php\n\nclass {{{ Broken\n");

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertStringContainsString('no directive can be called dead by this run', $tester->getDisplay());
    }

    /**
     * A directory inside the scanned tree that this process may not list is
     * part of the tree the run did not read, so the run is incomplete and says
     * so — it is not an internal failure of the tool.
     *
     * This case used to be the product's only way of producing an
     * unrecognised exception, and so was route 28's witness. It is no longer
     * either: discovery records the unread subtree instead of letting
     * `RecursiveDirectoryIterator` throw, and the verdict moved from exit 1 to
     * exit 4. The ladder's fallback keeps its own witness below.
     */
    #[Test]
    public function itAnswersExitFourWhenAScannedDirectoryCannotBeRead(): void
    {
        if (posix_getuid() === 0) {
            self::markTestSkipped('Root ignores directory permission bits.');
        }

        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));
        mkdir($this->tempDir . '/src/blocked');
        chmod($this->tempDir . '/src/blocked', 0o000);

        try {
            $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);
        } finally {
            chmod($this->tempDir . '/src/blocked', 0o755);
        }

        self::assertSame(4, $tester->getStatusCode());
        self::assertStringContainsString('no directive can be called dead by this run', $tester->getDisplay());
    }

    /**
     * An exception the audit did not anticipate reaches the shared classifier
     * as an internal error, with exit 5 and the real error envelope.
     *
     * **The exception is planted rather than provoked, because nothing this
     * command can be given provokes one.** Eight inputs were measured against
     * the built binary: an unlistable scanned directory, an unreadable regular
     * `*.php` file and a symlink cycle all answer exit 4 through coverage; a
     * cache directory that cannot be created or written, a computed metric
     * naming an unknown variable, a malformed configuration file and a
     * `--config` that is a directory are all refused as configuration, exit 3;
     * and a cache entry that cannot be written is swallowed by the cache. That
     * is the point of a fallback clause — it exists for what the product did
     * not anticipate, so a witness standing on a specific anticipated failure
     * dies the day that failure is handled properly, which is exactly what
     * happened to the witness this one replaces.
     *
     * Only the audit is a stub. The preflight, the presenter and the run's own
     * configuration are the container's, so what is measured is the command's
     * real ladder and the real error envelope.
     */
    #[Test]
    public function itAnswersExitFiveForAnUnrecognisedExceptionFromTheAudit(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $audit = self::createStub(DirectiveAuditInterface::class);
        $audit->method('auditDirectives')
            ->willThrowException(new RuntimeException('the audit collaborator failed in a way nobody named'));

        $tester = new CommandTester($this->commandWithAudit($audit));
        $this->executeInFixture(
            $tester,
            ['paths' => [$this->tempDir . '/src'], '--config' => $this->writeConfig("{}\n")],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(5, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Internal error:', $tester->getErrorOutput());
    }

    /**
     * The production command with one collaborator replaced. The preflight is
     * not a public service, so it is borrowed from the container's own
     * instance rather than rebuilt here — a second construction of it would be
     * a second definition of what the command runs.
     */
    private function commandWithAudit(DirectiveAuditInterface $audit): DirectivesCommand
    {
        $container = self::container();
        $composed = $container->get(DirectivesCommand::class);
        self::assertInstanceOf(DirectivesCommand::class, $composed);

        $preflight = (new ReflectionProperty(DirectivesCommand::class, 'preflight'))->getValue($composed);
        self::assertInstanceOf(AnalysisPreflight::class, $preflight);

        $presenter = $container->get(RefusalPresenter::class);
        self::assertInstanceOf(RefusalPresenter::class, $presenter);

        return new DirectivesCommand($audit, $preflight, new AnswerDelivery($presenter));
    }

    #[Test]
    public function itRefusesAnUnknownFormat(): void
    {
        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--format' => 'yaml']);

        self::assertSame(3, $tester->getStatusCode());
        self::assertStringContainsString('Unknown format "yaml"', $tester->getErrorOutput());
    }

    /** No `--sweep` at all must run exactly what `--sweep=narrow` runs, not a third scope. */
    #[Test]
    public function itDefaultsToTheNarrowSweep(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $report = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--format' => 'json',
        ])->getDisplay());

        self::assertSame('narrow', $report['sweep']);
    }

    #[Test]
    public function itAcceptsAnExplicitFullSweep(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $report = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--format' => 'json',
            '--sweep' => 'full',
        ])->getDisplay());

        self::assertSame('full', $report['sweep']);
        self::assertSame('effective', $report['directives'][0]['effect']);
    }

    /**
     * The sweep field is printed on every run, not only the expensive one — a
     * reader comparing two reports must be able to see which measurement each
     * came from without re-running the command.
     */
    #[Test]
    public function itPrintsTheSweepScopeInBothFormats(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));

        $text = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--sweep' => 'full',
        ])->getDisplay();
        $json = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--format' => 'json',
            '--sweep' => 'full',
        ])->getDisplay());

        self::assertSame('full', $json['sweep']);
        self::assertStringContainsString(
            'full — each directive is judged by re-executing every enabled rule',
            $text,
        );
    }

    /**
     * A caller who mistypes `--sweep` has asked for a measurement this command
     * cannot make. Both formats must refuse before running anything, exactly as
     * an unknown `--format` does.
     */
    #[Test]
    public function itRefusesAnUnknownSweep(): void
    {
        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--sweep' => 'quick']);

        self::assertSame(3, $tester->getStatusCode());
        self::assertStringContainsString('Unknown sweep "quick"', $tester->getErrorOutput());
        self::assertStringContainsString('narrow', $tester->getErrorOutput());
        self::assertStringContainsString('full', $tester->getErrorOutput());
    }

    #[Test]
    public function itRefusesAnUnknownSweepInJson(): void
    {
        $tester = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--sweep' => 'quick',
            '--format' => 'json',
        ]);

        $decoded = self::decode($tester->getDisplay());
        self::assertSame(3, $tester->getStatusCode());
        self::assertSame(3, $decoded['exit_code']);
        self::assertStringContainsString('Unknown sweep "quick"', $decoded['error']);
    }

    #[Test]
    public function itReportsAnUnreadableConfigAsAConfigurationError(): void
    {
        $tester = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->tempDir . '/does-not-exist.yaml',
        ]);

        self::assertSame(3, $tester->getStatusCode());
        // Pin the presenter's exact frame here: this command has its own
        // refusal route and must not rely on coverage from another command.
        self::assertStringContainsString('Configuration error:', $tester->getErrorOutput());
    }

    #[Test]
    public function itPrintsTheErrorEnvelopeInJson(): void
    {
        $tester = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->tempDir . '/does-not-exist.yaml',
            '--format' => 'json',
        ]);

        $decoded = self::decode($tester->getDisplay());
        self::assertStringContainsString('Configuration error:', $decoded['error']);
        self::assertSame(3, $decoded['exit_code']);
    }

    /** Two projections of one measurement cannot be allowed to say different things. */
    #[Test]
    public function itSaysTheSameThingInBothFormats(): void
    {
        $this->writeSource('Live.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));
        $this->writeSource('Dead.php', self::sevenParameterMethod(
            '@qmx-threshold complexity.ccn warning=50 error=80 — dead',
        ));

        $text = $this->audit(['paths' => [$this->tempDir . '/src']])->getDisplay();
        $json = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--format' => 'json',
        ])->getDisplay());

        self::assertSame(2, $json['summary']['total']);
        self::assertSame(1, $json['summary']['effective']);
        self::assertSame(1, $json['summary']['inert']);
        self::assertStringContainsString('2 directive(s): 1 effective, 0 applied-boundary-only, 0 guard, 1 inert, 0 unmeasured, 0 refused', $text);
        foreach ($json['directives'] as $directive) {
            self::assertStringContainsString(
                \sprintf('%s:%d', $directive['file'], $directive['line']),
                $text,
            );
        }
    }

    /**
     * The audited file set must be the one an analysis of the same
     * configuration would have measured. Dropping the discovery the command
     * resolves — the plausible simplification — silently audits a wider tree
     * than the project analyses, and a verdict is relative to the tree.
     */
    #[Test]
    public function itAnalysesTheSameFilesAsCheckUnderTheSameExcludes(): void
    {
        $this->writeSource('Kept.php', self::sevenParameterMethod(
            '@qmx-threshold code-smell.long-parameter-list warning=9 error=12 — live',
        ));
        mkdir($this->tempDir . '/src/generated', 0o755, true);
        file_put_contents(
            $this->tempDir . '/src/generated/Skipped.php',
            self::sevenParameterMethod('@qmx-threshold complexity.ccn warning=50 error=80 — dead', 'Skipped'),
        );
        $config = $this->writeConfig("exclude:\n  - subtree: src/generated\n");

        $workingDirectory = getcwd();
        self::assertNotFalse($workingDirectory);
        try {
            chdir($this->tempDir);
            $audit = self::decode($this->audit([
                'paths' => ['src'],
                '--config' => $config,
                '--format' => 'json',
            ])->getDisplay());

            $check = self::decode($this->runCheck([
                'paths' => ['src'],
                '--config' => $config,
                '--format' => 'json',
            ])->getDisplay());
        } finally {
            chdir($workingDirectory);
        }

        self::assertSame($check['coverage']['analyzed'], $audit['scope']['analyzed_files']);
        self::assertSame(1, $audit['scope']['analyzed_files']);
        self::assertCount(1, $audit['directives']);
        self::assertStringNotContainsString('generated', $audit['directives'][0]['file']);
    }

    #[Test]
    public function itLeavesOutWhatTheExcludeOptionNames(): void
    {
        $this->writeSource('Kept.php', "<?php\nnamespace Fixture;\nclass Kept {}\n");
        mkdir($this->tempDir . '/src/generated', 0o755, true);
        file_put_contents(
            $this->tempDir . '/src/generated/Skipped.php',
            self::sevenParameterMethod('@qmx-threshold complexity.ccn warning=50 error=80 — dead', 'Skipped'),
        );
        $workingDirectory = getcwd();
        self::assertNotFalse($workingDirectory);
        try {
            chdir($this->tempDir);
            $audits = array_map(
                fn(array $exclude): array => self::decode($this->audit(['paths' => ['src'], '--format' => 'json'] + $exclude)->getDisplay()),
                [[], ['--exclude' => ['subtree:src/generated']]],
            );
        } finally {
            chdir($workingDirectory);
        }

        self::assertSame([2, 1], array_map(static fn(array $audit): int => $audit['scope']['analyzed_files'], $audits));
        self::assertSame([1, 0], array_map(static fn(array $audit): int => \count($audit['directives']), $audits));
    }

    /**
     * Switching the directive rule off silences its channels. It must not
     * silence the audit's own answer about suppressions, which would read as
     * "this tree carries no annotations" beside real threshold verdicts.
     */
    #[Test]
    public function itStillJudgesSuppressionsWhenTheDirectiveRuleIsDisabled(): void
    {
        $this->writeSource('Ignored.php', <<<'SOURCE'
            <?php

            namespace Fixture;

            final class Ignored
            {
                /** @qmx-ignore complexity.ccn — nothing to silence */
                public function trivial(): int
                {
                    return 1;
                }
            }
            SOURCE);
        $config = $this->writeConfig("disabled_rules: ['annotation.directive']\n");

        $report = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $config,
            '--format' => 'json',
        ])->getDisplay());

        self::assertCount(1, $report['directives']);
        self::assertSame('symbol', $report['directives'][0]['form']);
        self::assertSame(['disabled_rules[0]: annotation.directive'], $report['selection']['disabled']);
    }

    #[Test]
    public function itReportsIdenticalDirectivesFromTwoCommentsOnOneLineAsTwoSites(): void
    {
        $this->writeSource('Separate.php', <<<'SOURCE'
            <?php
            /* @qmx-ignore-next-line complexity.ccn -- reason */ // @qmx-ignore-next-line complexity.ccn -- reason
            function trivial(): int { return 1; }
            SOURCE);
        $report = self::decode($this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->writeConfig(self::WITHOUT_COUPLING),
            '--format' => 'json',
        ])->getDisplay());

        self::assertCount(2, $report['directives']);
        self::assertSame([2, 2], array_column($report['directives'], 'line'));
        self::assertSame(['next-line', 'next-line'], array_column($report['directives'], 'form'));
    }

    #[Test]
    public function itPublishesEveryInvalidThresholdAsOneRefusedSite(): void
    {
        foreach ([
            '@qmx-threshold complexity.ccn',
            '@qmx-threshold complexity.ccn warning=-5 error=10',
            '@qmx-threshold maintainability.mi warning=20 error=40',
            '@qmx-threshold complexity.ccn -- reason only',
            "@qmx-threshold complexity.ccn 10\n * @qmx-threshold complexity.ccn 20",
        ] as $annotation) {
            $this->writeSource('Invalid.php', self::sevenParameterMethod($annotation));
            $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--format' => 'json']);
            $report = self::decode($tester->getDisplay());
            $refused = array_values(array_filter($report['directives'], static fn(array $row): bool => $row['effect'] === 'refused'));
            self::assertCount(1, $refused, $annotation);
            self::assertCount(1, $refused[0]['refusals'], $annotation);
            self::assertSame('annotation.invalid-threshold', $refused[0]['refusals'][0]['channel'], $annotation);
            self::assertNotSame('', $refused[0]['refusals'][0]['message']);
            self::assertSame(2, $tester->getStatusCode(), $annotation);
        }
    }

    #[Test]
    public function itLetsFinalSelectionDecideWhetherARefusalFails(): void
    {
        foreach ([
            ['@qmx-ignore no.such.channel -- typo', 'annotation.unresolved-directive', 'complexity.ccn', 0],
            ['@qmx-ignore no.such.channel -- typo', 'annotation.unresolved-directive', 'annotation.unresolved-directive', 2],
            ['@qmx-threshold annotation.directive warning=1', 'annotation.unsupported-threshold', 'complexity.ccn', 0],
            ['@qmx-threshold annotation.directive warning=1', 'annotation.unsupported-threshold', 'annotation.directive', 2],
            ['@qmx-threshold complexity.ccn warning=-5', 'annotation.invalid-threshold', 'code-smell.long-parameter-list', 0],
            ['@qmx-threshold complexity.ccn warning=-5', 'annotation.invalid-threshold', 'complexity.ccn', 2],
        ] as [$annotation, $channel, $selected, $exit]) {
            $this->writeSource('Selected.php', self::sevenParameterMethod($annotation));
            $tester = $this->audit([
                'paths' => [$this->tempDir . '/src'], '--format' => 'json', '--only-rule' => [$selected],
            ]);
            $report = self::decode($tester->getDisplay());
            self::assertCount(1, $report['directives'], $annotation . '/' . $selected);
            self::assertSame('refused', $report['directives'][0]['effect']);
            self::assertSame($channel, $report['directives'][0]['refusals'][0]['channel']);
            self::assertSame($exit, $tester->getStatusCode(), $annotation . '/' . $selected);
            self::assertSame($exit, $report['exit_code']);
        }
    }

    #[Test]
    public function itPrioritizesIncompleteCoverageOverARefusedDirective(): void
    {
        $this->writeSource('Refused.php', self::sevenParameterMethod('@qmx-ignore no.such.channel -- typo'));
        $this->writeSource('Broken.php', "<?php\nclass {{{ Broken\n");
        $tester = $this->audit(['paths' => [$this->tempDir . '/src'], '--format' => 'json']);
        $report = self::decode($tester->getDisplay());
        self::assertSame(4, $tester->getStatusCode());
        self::assertSame(4, $report['exit_code']);
        self::assertCount(1, $report['directives']);
        self::assertSame('refused', $report['directives'][0]['effect']);

        $command = self::container()->get(DirectivesCommand::class);
        self::assertInstanceOf(DirectivesCommand::class, $command);
        self::assertStringContainsString('<info>2</info> at least one publishable refusal or observable inert directive', $command->getHelp());
        self::assertStringContainsString('<info>4</info> incomplete run takes precedence', $command->getHelp());
    }

    #[Test]
    public function itPrintsARefusedTagWithoutATrailingSpace(): void
    {
        $this->writeSource('Empty.php', self::sevenParameterMethod('@qmx-threshold'));
        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);
        $lines = array_values(array_filter(explode("\n", $tester->getDisplay()), static fn(string $line): bool => str_contains($line, '  @qmx-threshold')));
        self::assertCount(1, $lines);
        self::assertStringEndsWith('  @qmx-threshold', $lines[0]);
        self::assertStringContainsString('refused: annotation.unresolved-directive:', $tester->getDisplay());
    }

    #[Test]
    public function itWritesTheAstCacheToTheGivenCacheDirectory(): void
    {
        $cacheDir = $this->privateCacheDirectory();
        $this->writeSource('Plain.php', "<?php\nnamespace Fixture;\nclass Plain {}\n");

        $audit = $this->audit(['paths' => [$this->tempDir . '/src'], '--cache-dir' => $cacheDir, '--workers' => '0']);

        self::assertSame(0, $audit->getStatusCode(), $audit->getDisplay() . $audit->getErrorOutput());
        self::assertNotSame([], self::filesUnder($cacheDir), 'The audit must put its cache entries under --cache-dir.');
    }

    #[Test]
    public function itWritesNothingToTheCacheDirectoryUnderNoCache(): void
    {
        $cacheDir = $this->privateCacheDirectory();
        $this->writeSource('Plain.php', "<?php\nnamespace Fixture;\nclass Plain {}\n");

        $audit = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--no-cache' => true,
            '--cache-dir' => $cacheDir,
            '--workers' => '0',
            '--memory-limit' => '-1',
        ]);

        self::assertSame(0, $audit->getStatusCode(), $audit->getDisplay() . $audit->getErrorOutput());
        self::assertSame([], self::filesUnder($cacheDir));
    }

    private function privateCacheDirectory(): string
    {
        $dir = sys_get_temp_dir() . '/qmx-directives-cache-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        $this->cacheDirectories[] = $dir;

        return $dir;
    }

    /** @return list<string> */
    private static function filesUnder(string $directory): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Every run gets an explicit configuration document, and that is not
     * tidiness: without `--config` the resolver picks up the repository's own
     * `qmx.yaml` from the working directory, and the fixtures below would be
     * judged against this project's tuned boundaries instead of the defaults
     * they were written for.
     *
     * @param array<string, mixed> $input
     */
    private function audit(array $input): CommandTester
    {
        $input['--config'] ??= $this->writeConfig("{}\n");

        $container = self::container();
        $command = $container->get(DirectivesCommand::class);
        self::assertInstanceOf(DirectivesCommand::class, $command);

        $tester = new CommandTester($command);
        // Every refusal this command throws flows through
        // `RefusalPresenter`, which writes the human (`text`) form to
        // stderr — separately captured so a
        // human-format assertion can read it from `getErrorOutput()` rather
        // than the now-empty `getDisplay()`.
        $this->executeInFixture($tester, $input, ['capture_stderr_separately' => true]);

        return $tester;
    }

    /**
     * The exit-code rule alone, reached reflectively. Two of its branches —
     * an unobservable boundary and an incomplete run — need a report shape a
     * fixture cannot produce on demand, and the rule is exactly where the
     * question "does this verdict deserve a red build" is answered.
     */
    private static function exitCodeFor(DirectiveAuditReport $report): int
    {
        $method = new ReflectionMethod(DirectivesCommand::class, 'exitCodeFor');

        $exitCode = $method->invoke(null, $report, new RuleEnablement([], null));
        self::assertIsInt($exitCode);

        return $exitCode;
    }

    /** @param array<string, mixed> $input */
    private function runCheck(array $input): CommandTester
    {
        $input['--config'] ??= $this->writeConfig("{}\n");

        $container = self::container();
        $command = $container->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);

        $tester = new CommandTester($command);
        $this->executeInFixture($tester, $input);

        return $tester;
    }

    /** @param array<string, mixed> $input
     * @param array<string, mixed> $options
     */
    private function executeInFixture(CommandTester $tester, array $input, array $options = []): int
    {
        $previous = getcwd();
        self::assertNotFalse($previous);
        chdir($this->tempDir);
        try {
            return $tester->execute($input, $options);
        } finally {
            chdir($previous);
        }
    }

    private function writeSource(string $name, string $source): void
    {
        file_put_contents($this->tempDir . '/src/' . $name, $source);
    }

    private function writeConfig(string $body): string
    {
        $path = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($path, $body);

        return $path;
    }

    /**
     * A directive on a rule its configuration switched off is not the author's
     * mistake, and the command must not demand its removal.
     *
     * Three configurations, one directive, and the reason they belong in one
     * test: before this was fixed the flat one already answered correctly
     * while both per-level ones answered `Inert` on exit code 2, because the
     * answer was re-derived from the top-level `enabled` key alone. Keeping
     * them side by side is what makes a regression visible as a disagreement
     * between rows rather than as one changed string.
     */
    #[Test]
    #[DataProvider('provideDisablingConfigurations')]
    public function itLeavesADirectiveUnmeasuredWhenItsRuleIsSwitchedOff(string $rules): void
    {
        $this->writeSource('Branchy.php', self::branchyMethod(
            '@qmx-threshold complexity.ccn warning=1 error=2 — measured against a switched-off rule',
        ));

        $tester = $this->audit([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->writeConfig("rules:\n" . $rules),
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString(
            'unmeasured: the producer of the addressed channel did not run.',
            $tester->getDisplay(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDisablingConfigurations(): iterable
    {
        yield 'the whole rule' => ["  complexity.ccn:\n    enabled: false\n"];

        yield 'every level of it' => [
            "  complexity.ccn:\n    callable:\n      enabled: false\n    class:\n      enabled: false\n",
        ];

        yield 'the level the directive sits on' => [
            "  complexity.ccn:\n    callable:\n      enabled: false\n    class:\n      enabled: true\n",
        ];
    }

    /**
     * The other side of the same answer: a producer that does not report at
     * the directive's level was never switched off, and calling it disabled
     * would answer a question the directive did not ask. `coupling.cbo`
     * reports at class and namespace level, so a directive on a method is
     * simply inert.
     */
    #[Test]
    public function itDoesNotCallAProducerDisabledAtALevelItNeverReportsAt(): void
    {
        $this->writeSource('Branchy.php', self::branchyMethod(
            '@qmx-threshold coupling.cbo warning=1 error=2 — a level this rule never reports at',
        ));

        $tester = $this->audit(['paths' => [$this->tempDir . '/src']]);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('inert: removing it changes nothing.', $tester->getDisplay());
    }

    /** A method whose branches a cyclomatic boundary of 1/2 reports. */
    private static function branchyMethod(string $directive): string
    {
        return <<<PHP
            <?php

            namespace Fixture;

            class Branchy
            {
                /**
                 * {$directive}
                 */
                public function decide(int \$a, int \$b): int
                {
                    if (\$a > 0) { return 1; }
                    if (\$b > 0) { return 2; }
                    if (\$a > \$b) { return 3; }

                    return 4;
                }
            }
            PHP;
    }

    /**
     * Seven parameters and a straight line: the long-parameter-list boundaries
     * report it, and no complexity boundary ever will.
     */
    private static function sevenParameterMethod(string $directive, string $class = 'Fixture'): string
    {
        return <<<SOURCE
            <?php

            namespace Fixture;

            final class {$class}
            {
                /**
                 * {$directive}
                 */
                public function configure(
                    string \$one,
                    string \$two,
                    string \$three,
                    string \$four,
                    string \$five,
                    string \$six,
                    string \$seven,
                ): string {
                    return \$one . \$two . \$three . \$four . \$five . \$six . \$seven;
                }
            }
            SOURCE;
    }

    /** @return array<string, mixed> */
    private static function decode(string $display): array
    {
        $decoded = json_decode($display, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function measuredScope(): \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement
    {
        $root = \Qualimetrix\Core\Path\AbsolutePath::fromString('/fixture');

        return new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement(
            new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse($root, true, [], [], [], true, [], (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read($root)),
            [$root],
            \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState::Covered,
            [],
            new \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement(),
        );
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }
}
