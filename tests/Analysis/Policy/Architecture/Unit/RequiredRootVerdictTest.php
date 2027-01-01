<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ResolvedRuleOptions;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootAnswer;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootAudit;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootGaps;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootPlacement;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootWork;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(LayerDeclarationValidator::class)]
#[CoversClass(LayerDeclarationOptions::class)]
#[CoversClass(RootAudit::class)]
final class RequiredRootVerdictTest extends TestCase
{
    private const array POLICY = [
        'layers' => [['name' => 'orders', 'patterns' => ['Orders']], ['name' => 'billing', 'patterns' => ['Billing']]],
        'required_roots' => ['src' => ['orders']],
    ];

    #[Test]
    public function itJudgesEveryPhysicalDeclarationAndMissingChildIndependently(): void
    {
        $policy = self::POLICY;
        $policy['required_roots']['src/Billing'] = ['billing'];
        $original = $this->judge($policy, new RequiredRootEvidence(
            ['src' => true, 'src/Billing' => true],
            ['src/Billing/Renamed.php' => 'analyzed', 'src/functions.php' => 'analyzed'],
            [],
        ), [self::body('Billing\\Invoice', 'src/Billing/Renamed.php')]);
        self::assertSame(2, $original->evaluated);
        self::assertSame([[], []], array_column($original->answers, 'breaches'));

        $file = 'src/Orders/Moved.php';
        $moved = $this->judge($policy, new RequiredRootEvidence(['src' => true], [$file => 'analyzed'], []), [
            self::body('Billing\\Invoice', $file), self::body('Billing\\Invoice', $file, 1),
            self::body('Orders\\Valid', $file), self::body('Other\\Unknown', $file),
        ]);
        self::assertSame(2, $moved->evaluated);
        self::assertCount(3, array_unique(array_column($moved->answers[0]['breaches'], 'reference')));
        self::assertStringContainsString('unassigned', $moved->answers[0]['breaches'][2]['message']);
        self::assertStringContainsString('missing', $moved->answers[1]['breaches'][0]['message']);
    }

    #[Test]
    public function itRetainsVerifiedOmissionsWithoutProvingAbsenceAfterComparisonExhaustion(): void
    {
        $policy = self::POLICY + ['required_root_exceptions' => ['src/Later.php' => 'legacy']];
        $evidence = new RequiredRootEvidence(['.' => true], ['src/First.php' => 'omitted'], [], 'comparison stopped');
        $answer = $this->judge($policy, $evidence)->answers[0];
        self::assertSame('unjudged', $answer['state']);
        self::assertCount(1, $answer['breaches']);
        self::assertStringContainsString('First.php', $answer['breaches'][0]['message']);
        self::assertSame('unknown', $answer['evidence'][0]['status'] ?? null);
        self::assertStringContainsString('comparison stopped', implode(' ', $answer['reasons']));
    }

    #[Test]
    public function itKeepsInvalidBytesForPublicationWhileEscapingControlsInGapsAndOmissions(): void
    {
        $file = "src/\xFF\u{202E}\n.php";
        $evidence = new RequiredRootEvidence(['src' => true], [$file => 'omitted'], ["src/other\xFF\u{202E}\n" => 'listing failed']);
        $answer = $this->judge(self::POLICY, $evidence)->answers[0];
        self::assertStringContainsString("src/other\xFF%E2%80%AE%0A: listing failed", $answer['reasons'][0]);
        self::assertStringContainsString("src/\xFF%E2%80%AE%0A.php", $answer['breaches'][0]['message']);
    }

    #[Test]
    public function itRetainsKnownBreachesAlongsideGapsAndNarrowedEvidence(): void
    {
        $evidence = new RequiredRootEvidence(['src' => true], [
            'src/X.php' => 'analyzed', 'src/X/failed.php' => 'omitted', 'src/out.php' => 'omitted',
        ], ['src/X' => 'unreadable']);
        $bodies = [self::body('Billing\\Invoice', 'src/X.php')];
        $answer = $this->judge(self::POLICY, $evidence, $bodies)->answers[0];
        self::assertSame('unjudged', $answer['state']);
        self::assertCount(2, $answer['breaches']);
        self::assertSame(['src/X: unreadable'], $answer['reasons']);
        $scope = new ProjectScopeJudgement(projectSources: ['changed' => true, 'covered' => true]);
        $narrow = $this->judge(self::POLICY, $evidence, $bodies, scope: $scope)->answers[0];
        self::assertCount(2, $narrow['reasons']);
        self::assertCount(1, $narrow['breaches']);
        self::assertStringContainsString('src/X.php', $narrow['breaches'][0]['message']);
        self::assertContains($narrow['breaches'][0], $answer['breaches']);
        self::assertSame(1, $this->judge(self::POLICY, null)->unjudged);
        self::assertSame(1, $this->judge(self::POLICY, new RequiredRootEvidence([], [], ['.' => 'unknown']))->unjudged);
    }

    #[Test]
    public function itOnlyExcusesKnownOmissionsInTheDeclaringView(): void
    {
        $policy = ['views' => [
            'first' => self::POLICY + ['required_root_exceptions' => ['src/A.php' => 'ignored', 'src/B.php' => 'generated', 'src/C.php' => 'returned', 'src/δ.php' => 'gone']],
            'second' => self::POLICY + ['required_root_exceptions' => ['src/B.php' => 'other']],
        ]];
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], ['src/A.php' => 'omitted', 'src/B.php' => 'generated', 'src/C.php' => 'analyzed'], []);
        $result = $this->judge($policy, $evidence, [self::body('Billing\\Invoice', 'src/C.php')]);
        [$first, $second] = $result->answers;
        self::assertCount(1, $first['breaches']);
        self::assertCount(2, $second['breaches']);
        self::assertSame(['active', 'active', 'stale', 'stale'], array_column($first['evidence'] ?? [], 'status'));
        self::assertSame('other', $second['evidence'][0]['reason'] ?? null);
        self::assertStringNotContainsString('/project/', json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        $local = $this->judge($policy, $evidence, scope: new ProjectScopeJudgement(projectSources: ['changed' => true, 'covered' => false]));
        self::assertSame(['unknown'], array_values(array_unique(array_column($local->answers[0]['evidence'] ?? [], 'status'))));
    }

    #[Test]
    public function itRequiresCompleteSourceObservationOfTheOwningRootEvenForStableFiles(): void
    {
        $reason = "legacy\e[31m\nclient";
        $policy = self::POLICY + ['required_root_exceptions' => ['src/Link/X.php' => 'unknown', 'src/Orders/Z.php' => $reason, 'src/Y.php' => 'generated']];
        $survey = new RequiredRootEvidence(['.' => true, 'src' => true, 'src/Orders' => true], ['src/Y.php' => 'generated'], ['src/Link' => 'unverified link']);
        foreach ([null, new RootWork(entries: 1)] as $budget) {
            $result = $this->judge($policy, $survey, budget: $budget);
            self::assertSame(1, $result->unjudged);
            $evidence = $result->answers[0]['evidence'] ?? [];
            self::assertSame(['unknown', 'unknown', 'unknown'], array_column($evidence, 'status'));
            self::assertSame($reason, $evidence[1]['reason'] ?? null);
        }
        $stable = new RequiredRootEvidence($survey->directories, $survey->files, []);
        $limited = $this->judge($policy, $stable, budget: new RootWork(entries: 1));
        self::assertSame(1, $limited->unjudged);
        self::assertSame(['stale', 'stale', 'active'], array_column($limited->answers[0]['evidence'] ?? [], 'status'));
        $exhausted = new RequiredRootEvidence($survey->directories, $survey->files, ['.' => 'inventory limit']);
        self::assertSame(['unknown', 'unknown', 'unknown'], array_column($this->judge($policy, $exhausted)->answers[0]['evidence'] ?? [], 'status'));
    }

    #[Test]
    public function itCutsConflictingAncestorsBeforeJudgingPossibleOwners(): void
    {
        $file = 'src/X.php';
        $invoice = self::body('Orders\\Invoice', $file);
        $a = self::body('Base', 'lib/A.php');
        $b = self::body('Base', 'lib/B.php');
        $edges = [
            Dependency::ofKind($invoice->declaration, $a->logical, DependencyType::Extends, Location::none()),
            Dependency::ofKind($a->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Trusted')), DependencyType::Implements, Location::none()),
        ];
        $policy = self::POLICY;
        array_unshift($policy['layers'], ['name' => 'trusted', 'implements' => ['\\Trusted']]);
        $evidence = new RequiredRootEvidence(['src' => true], [$file => 'analyzed'], []);
        foreach ([[$a, $b], [$b, $a]] as $bases) {
            foreach ([['orders'], ['trusted'], ['trusted', 'orders'], ['billing']] as $allowed) {
                $policy['required_roots']['src'] = $allowed;
                $result = $this->judge($policy, $evidence, [$invoice, ...$bases], $edges);
                self::assertSame((int) ($allowed === ['billing']), \count($result->answers[0]['breaches']));
                self::assertSame((int) ($allowed === ['orders'] || $allowed === ['trusted']), $result->unjudged);
            }
        }
        $policy['required_roots']['src'] = ['trusted'];
        self::assertSame(1, $this->judge($policy, $evidence, [$invoice, $a, self::body('Other', 'lib/B.php'), self::body('Other', 'lib/C.php')], $edges)->evaluated);
    }

    #[Test]
    public function itRetainsOnlyEarlierBreachesWhenTheFirstDisputedAncestorRequiresALateBinding(): void
    {
        $first = self::body('Billing\\Invoice', 'src/First.php');
        $base = self::body('Base', 'lib/Base.php');
        $others = [$base, self::body('Base', 'lib/Other.php')];
        // The global pass fits; rebuilding the index for all declarations does not.
        foreach (range(1, 40) as $i) {
            $others[] = self::body(str_repeat('LongName', 6) . $i, "lib/F$i.php");
        }
        foreach (['src', 'late'] as $root) {
            $file = "$root/Last.php";
            $last = self::body('Billing\\Last', $file);
            $evidence = new RequiredRootEvidence(['src' => true, $root => true], ['src/First.php' => 'analyzed', $file => 'analyzed'], []);
            $bodies = [$first, $last, ...$others];
            $edges = [Dependency::ofKind($last->declaration, $base->logical, DependencyType::Extends, Location::none())];
            $late = self::POLICY;
            $late['required_roots'] = [$root => ['orders']];
            foreach ([true, false] as $cheapFirst) {
                $views = ['early' => self::POLICY, 'late' => $late];
                $section = ['views' => $cheapFirst ? $views : array_reverse($views)];
                $observed = [$first->logical->symbolPath, $last->logical->symbolPath];
                $complete = $this->judge($section, $evidence, $bodies, $edges, observed: $observed);
                self::assertSame(2, $complete->evaluated);
                $limited = $this->judge($section, $evidence, $bodies, $edges, budget: new RootWork(bytes: 110_000), observed: $observed);
                $same = $root === 'src';
                self::assertSame(!$same && $cheapFirst ? 1 : 0, $limited->evaluated);
                self::assertCount((int) ($same || $cheapFirst), $limited->answers[0]['breaches']);
                if ($same || $cheapFirst) {
                    self::assertStringContainsString('First.php', $limited->answers[0]['breaches'][0]['message']);
                }
                self::assertSame(['Assignment byte budget exhausted.'], $limited->answers[1]['reasons']);
                self::assertSame([], $limited->answers[1]['breaches']);
            }
        }
    }

    #[Test]
    public function itRefusesOnlyUnfinishedWitnessConsumersAndNeverRetriesThePrivateFactory(): void
    {
        $template = [
            'layers' => [['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**']], ['name' => 'other', 'patterns' => ['Billing']]],
            'required_roots' => ['src' => ['other'], 'func' => ['other']],
        ];
        $static = $template;
        array_shift($static['layers']);
        $bodies = [self::body('A', 'src/A.php'), self::body('B', 'src/B.php')];
        $graph = AdjacencyGraphBuilder::builder()->build([], $bodies)->graph;
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph);
        $section = ['views' => ['first' => $template, 'static' => $static, 'direct' => $template, 'last' => $template]];
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));
        $policy->prepare($graph, array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies));
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $files = ['func/F.php' => 'analyzed', 'src/A.php' => 'analyzed', 'src/B.php' => 'analyzed'];
        foreach (['factory', 'expansion', 'shared'] as $stage) {
            $calls = 0;
            $factory = static function () use (&$calls, $stage): ClassSet {
                ++$calls;
                if ($stage === 'factory') {
                    $checkpoint = ExpansionWork::witnessBudget()->checkpoint;
                    self::assertNotNull($checkpoint);
                    $checkpoint(268_435_456);
                }
                $work = AssignmentWork::forPlacement(1, failureCode: $stage === 'shared' ? 0 : AssignmentLimit::WITNESS);
                return new ClassSet([], new ClassContextFactory($work));
            };
            $views = [];
            foreach ($prepared->all() as $view) {
                $views[$view->name()] = match ($view->name()) {
                    'first', 'last' => $view->withExpansion($view->registry(), $view->templates->forPlacement($factory)),
                    default => $view,
                };
            }
            $files = array_reverse($files, true);
            $evidence = new RequiredRootEvidence(['src' => true, 'func' => true], $files, []);
            $placement = new RootPlacement($views, $context, $evidence, new RootGaps([]));
            $budget = new RootWork();
            foreach ($views as $name => $view) {
                $roots = $view->declarations->requiredRoots;
                $src = new RootAnswer('src', $name, 'src', $roots, $budget);
                $func = new RootAnswer('func', $name, 'func', $roots, $budget);
                $placement->judge($name, ['src' => $src, 'func' => $func], $budget);
                $blocked = $stage === 'shared' || $name === 'first' || $name === 'last';
                self::assertCount($blocked ? 1 : 0, $src->reasons, "$stage $name");
                self::assertCount($blocked ? 0 : 2, $src->breaches);
                self::assertCount($stage === 'shared' ? 1 : 0, $func->reasons);
            }
            self::assertSame(1, $calls);
        }
    }

    #[Test]
    public function itKeepsTheCompletedRootWhenASeparateWitnessBudgetFailsDuringTheNextLookup(): void
    {
        $section = [
            'layers' => [
                ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**']],
                ['name' => 'other', 'patterns' => ['Billing']],
            ],
            'required_roots' => ['first' => ['other'], 'last' => ['other']],
        ];
        $bodies = [self::body('A', 'first/A.php'), self::body(str_repeat('Long', 5000), 'last/B.php')];
        $graph = AdjacencyGraphBuilder::builder()->build([], $bodies)->graph;
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));
        $policy->prepare($graph, array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies));
        $view = $policy->getPreparedConfiguration()?->get('default');
        self::assertNotNull($view);
        $work = AssignmentWork::forPlacement(bytes: 10_000, failureCode: AssignmentLimit::WITNESS);
        $templates = $view->templates->forPlacement(static fn(): ClassSet => new ClassSet([], new ClassContextFactory($work)));
        $views = ['default' => $view->withExpansion($view->registry(), $templates)];
        $evidence = new RequiredRootEvidence(['first' => true, 'last' => true], ['first/A.php' => 'analyzed', 'last/B.php' => 'analyzed'], []);
        $placement = new RootPlacement($views, new AnalysisContext(new InMemoryMetricRepository(), $graph), $evidence, new RootGaps([]));
        $budget = new RootWork();
        $roots = $view->declarations->requiredRoots;
        $first = new RootAnswer('first', 'default', 'first', $roots, $budget);
        $last = new RootAnswer('last', 'default', 'last', $roots, $budget);
        $placement->judge('default', ['first' => $first, 'last' => $last], $budget);
        self::assertCount(1, $first->breaches);
        self::assertSame([], $first->reasons);
        self::assertSame(['Assignment byte budget exhausted.'], $last->reasons);
        self::assertSame([], $last->breaches);
    }

    #[Test]
    public function itSharesReplayCapacityAcrossViewsOnlyForVerifiedNamedDeclarations(): void
    {
        $template = ['name' => 'region-{m}', 'patterns' => ['{m}\\**'], 'exclude' => ['implements' => ['\\Trusted']]];
        $view = [
            'layers' => [$template, ['name' => 'other', 'patterns' => ['**']]],
            'required_roots' => ['plain' => ['other']],
        ];
        $empty = $view;
        $empty['required_roots'] = ['func' => ['other']];
        $zero = $view;
        $zero['layers'][0]['patterns'] = ['Absent\\{m}\\**'];
        $evidence = new RequiredRootEvidence(['plain' => true, 'func' => true], ['plain/P.php' => 'analyzed', 'func/F.php' => 'analyzed'], []);
        $plain = self::body('Plain', 'plain/P.php');
        $duplicate = self::body('Orders\\O', 'lib/O.php');
        $bodies = [$plain, self::body('Orders\\O', 'src/O.php'), $duplicate, self::body('Billing\\B', 'lib/B.php')];
        $edge = Dependency::ofKind($duplicate->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Trusted')), DependencyType::Implements, Location::none());
        $views = ['functions' => $empty, 'first' => $view, 'second' => $view, 'zero' => $zero];
        foreach ([3, 4, 3] as $limit) {
            $result = $this->judge(['views' => $views, 'max_expanded_layers' => $limit], $evidence, $bodies, [$edge]);
            self::assertSame($limit < 4 ? 1 : 0, $result->unjudged);
            self::assertSame('evaluated', $result->answers[0]['state']);
            self::assertSame('evaluated', $result->answers[1]['state']);
            self::assertSame('evaluated', $result->answers[3]['state']);
            if ($limit < 4) {
                self::assertStringContainsString('max_expanded_layers', $result->answers[2]['reasons'][0]);
            }
        }
    }

    #[Test]
    public function itKeepsCertainStaticPredicatesWhenTemplateInstancesCannotBeRecovered(): void
    {
        $file = 'plain/P.php';
        $duplicate = self::body('Orders\\O', 'lib/O.php');
        $trusted = new LogicalClassPath(SymbolPath::fromClassFqn('Trusted'));
        $plain = self::body('Plain', $file);
        $bodies = [$plain, self::body('datetime', $file), self::body('Orders\\O', 'src/O.php'), $duplicate, self::body('Billing\\B', 'lib/B.php')];
        $edges = [
            Dependency::ofKind($duplicate->declaration, $trusted, DependencyType::Implements, Location::none()),
            Dependency::ofKind($plain->declaration, $trusted, DependencyType::Implements, Location::none()),
        ];
        $view = [
            'layers' => [
                ['name' => 'excluded', 'patterns' => ['class(Plain)'], 'exclude' => ['implements' => ['\\Trusted']]],
                ['name' => 'blocked', 'suffix' => ['lain'], 'implements' => ['\\Trusted'], 'match' => 'all'],
                ['name' => 'wrong', 'patterns' => ['class(datetime)']],
                ['name' => 'builtin', 'patterns' => ['class(DateTime)']],
                ['name' => 'region-{m}', 'patterns' => ['{m}\\**'], 'exclude' => ['implements' => ['\\Trusted']]],
                ['name' => 'other', 'patterns' => ['**']],
            ],
            'required_roots' => ['plain' => ['excluded', 'wrong', 'other'], 'func' => ['other']],
        ];
        $evidence = new RequiredRootEvidence(['plain' => true, 'func' => true], [$file => 'analyzed', 'func/F.php' => 'analyzed'], []);
        $references = [];
        foreach ([2, 4] as $limit) {
            $result = $this->judge(['views' => ['first' => $view, 'second' => $view], 'max_expanded_layers' => $limit], $evidence, $bodies, $edges);
            self::assertTrue($result->complete);
            $breaches = array_merge(...array_column($result->answers, 'breaches'));
            self::assertCount(4, $breaches);
            $references[] = array_column($breaches, 'reference');
        }
        self::assertSame($references[0], $references[1]);
    }

    #[Test]
    public function itNamesTheExpansionCeilingWhenAContestedExclusionRestoresAnInstance(): void
    {
        $file = 'src/O.php';
        $order = self::body('Orders\\O', $file);
        $duplicate = self::body('Orders\\O', 'lib/O.php');
        $other = self::body('Billing\\B', 'lib/B.php');
        $trusted = Dependency::ofKind($duplicate->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Trusted')), DependencyType::Implements, Location::none());
        $policy = [
            'layers' => [
                ['name' => 'region-{m}', 'patterns' => ['{m}\\**'], 'exclude' => ['implements' => ['\\Trusted']]],
                ['name' => 'other', 'patterns' => ['**']],
            ],
            'required_roots' => ['src' => ['other']],
        ];
        $evidence = new RequiredRootEvidence(['src' => true], [$file => 'analyzed'], []);
        foreach ([1, 2] as $limit) {
            $result = $this->judge($policy + ['max_expanded_layers' => $limit], $evidence, [$order, $duplicate, $other], [$trusted]);
            $reasons = implode(' ', $result->answers[0]['reasons']);
            self::assertSame($limit === 1, str_contains($reasons, 'architecture.max_expanded_layers (1)'), $reasons);
        }
    }

    #[Test]
    public function itReplaysTemplateExclusionAndEarlierOwnershipWithoutMergedAncestorFacts(): void
    {
        $file = 'src/Orders/O.php';
        $order = self::body('Orders\\O', $file);
        $a = self::body('Base', 'lib/A.php');
        $b = self::body('Base', 'lib/B.php');
        $parent = Dependency::ofKind($order->declaration, $a->logical, DependencyType::Extends, Location::none());
        $trusted = Dependency::ofKind($a->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Trusted')), DependencyType::Implements, Location::none());
        $policy = [
            'layers' => [
                ['name' => 'region-{m}', 'patterns' => ['{m}\\**'], 'exclude' => ['implements' => ['\\Trusted']]],
                ['name' => 'orders', 'patterns' => ['Orders']],
                ['name' => 'other', 'patterns' => ['**']],
            ],
            'required_roots' => ['src/Orders' => ['orders']],
        ];
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true, 'src/Orders' => true], [$file => 'analyzed'], []);
        $pass = $this->judge($policy, $evidence, [$order, $a], [$parent, $trusted]);
        self::assertTrue($pass->complete);
        self::assertSame([], $pass->answers[0]['breaches']);
        $fail = $this->judge($policy, $evidence, [$order, $b], [$parent]);
        self::assertTrue($fail->complete);
        self::assertCount(1, $fail->answers[0]['breaches']);
        foreach ([[$a, $b], [$b, $a]] as $bases) {
            $mixed = $this->judge($policy, $evidence, [$order, ...$bases], [$parent, $trusted]);
            self::assertSame(1, $mixed->unjudged);
            self::assertSame([], $mixed->answers[0]['breaches']);
            self::assertStringContainsString('region-Orders', $mixed->answers[0]['reasons'][0]);
        }
        $policy['layers'] = [$policy['layers'][1], $policy['layers'][0], $policy['layers'][2]];
        $shadowed = $this->judge($policy, $evidence, [$order, $a, $b], [$parent, $trusted]);
        self::assertTrue($shadowed->complete);
        self::assertSame([], $shadowed->answers[0]['breaches']);
        // The merged graph makes the earlier layer absorb the template witness.
        // With the header cut, that layer and the restored instance can both win.
        $policy['layers'][0] = ['name' => 'orders', 'implements' => ['\\Trusted']];
        unset($policy['layers'][1]['exclude']);
        $absorbed = $this->judge($policy, $evidence, [$order, $a, $b], [$parent, $trusted]);
        self::assertSame(1, $absorbed->unjudged);
        self::assertStringContainsString('region-Orders', $absorbed->answers[0]['reasons'][0]);
    }

    /** @return iterable<string, array{list<array<string,mixed>>, list<string>, list<string>}> */
    public static function conditionalOwners(): iterable
    {
        $trusted = ['name' => 'trusted', 'implements' => ['\\Trusted']];
        $region = ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**']];
        $late = ['name' => 'late-{m}', 'patterns' => ['App\\{m}\\Target']];
        $uncertain = ['implements' => ['\\Special']];
        $excluded = ['exclude' => ['suffix' => ['Target']]];
        $uncertainExclude = ['exclude' => $uncertain];
        $uncertainOwn = ['match' => 'all'] + $uncertain;
        yield 'self witness' => [[$trusted, $region], ['orders'], ['trusted', 'region-Sales']];
        yield 'allowed early outcome' => [[$trusted, $region], ['trusted'], ['trusted', 'region-Sales']];
        yield 'excluded witness' => [[$trusted, $region + $excluded], ['orders'], ['trusted', 'orders']];
        yield 'unknown exclusion' => [[$trusted, $region + $uncertainExclude], ['orders'], ['trusted', 'region-Sales', 'orders']];
        yield 'unknown positive' => [[$trusted, $region + $uncertainOwn], ['orders'], ['trusted', 'region-Sales', 'orders']];
        yield 'earlier exclusion uncertain' => [[['name' => 'early', 'patterns' => ['App\\Sales'], 'exclude' => $uncertain], $region], ['orders'], ['early', 'region-Sales']];
        yield 'self witness excludes later template' => [[$trusted, $region, $late], ['orders'], ['trusted', 'region-Sales']];
        yield 'late self witness after uncertain exclusion' => [[$trusted, $region + $uncertainExclude, $late], ['orders'], ['trusted', 'region-Sales', 'late-Sales']];
        yield 'late self witness after uncertain positive' => [[$trusted, $region + $uncertainOwn, $late], ['orders'], ['trusted', 'region-Sales', 'late-Sales']];
        yield 'no certain witness' => [[$trusted, $region + $uncertainOwn, $late + ['exclude' => ['implements' => ['\\Restricted']]]], ['orders'], ['trusted', 'region-Sales', 'late-Sales', 'orders']];
    }

    /**
     * @param list<array<string,mixed>> $layers
     * @param list<string> $allowed
     * @param list<string> $owners
     */
    #[Test]
    #[DataProvider('conditionalOwners')]
    public function itCorrelatesTheWitnessWithTheClassReachingItsTemplate(array $layers, array $allowed, array $owners): void
    {
        $section = [
            'layers' => [...$layers, ['name' => 'orders', 'patterns' => ['App']], ['name' => 'other', 'patterns' => ['**']]],
            'required_roots' => ['src' => $allowed],
        ];
        $target = self::body('App\\Sales\\Target', 'src/Target.php');
        $a = self::body('Base', 'lib/A.php');
        $b = self::body('Base', 'lib/B.php');
        $parent = Dependency::ofKind($target->declaration, $a->logical, DependencyType::Extends, Location::none());
        $implements = Dependency::ofKind($a->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Trusted')), DependencyType::Implements, Location::none());
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], ['src/Target.php' => 'analyzed'], []);
        foreach ([[$a, $b], [$b, $a], []] as $bases) {
            $answer = $this->judge($section, $evidence, [$target, ...$bases], $bases === [] ? [$parent] : [$parent, $implements])->answers[0];
            $mixed = array_intersect($owners, $allowed) !== [];
            self::assertSame($mixed ? 'unjudged' : 'evaluated', $answer['state']);
            self::assertCount($mixed ? 0 : 1, $answer['breaches']);
            $message = $mixed ? $answer['reasons'][0] : $answer['breaches'][0]['message'];
            self::assertStringContainsString('ownership [' . implode(', ', $owners) . ']', $message);
        }
    }

    #[Test]
    public function itPreventsAClaimedWitnessFromCreatingALaterTemplateForAnotherClass(): void
    {
        $section = [
            'layers' => [
                ['name' => 'trusted', 'implements' => ['\\Trusted']],
                ['name' => 'first-{m}', 'patterns' => ['App\\{m}\\Witness*']],
                ['name' => 'late-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\WitnessA'], 'match' => 'all'],
                ['name' => 'orders', 'patterns' => ['App']],
            ],
            'required_roots' => ['src' => ['orders']],
        ];
        $witness = self::body('App\\Sales\\WitnessA', 'lib/A.php');
        $target = self::body('App\\Sales\\Target', 'src/Target.php');
        $edge = Dependency::ofKind($witness->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Unknown')), DependencyType::Extends, Location::none());
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], ['src/Target.php' => 'analyzed'], []);
        $answer = $this->judge($section, $evidence, [$witness, $target], [$edge])->answers[0];
        self::assertSame('evaluated', $answer['state']);
        self::assertSame([], $answer['breaches']);
        $section['layers'][1]['exclude'] = ['implements' => ['\\Special']];
        $answer = $this->judge($section, $evidence, [$witness, $target], [$edge])->answers[0];
        self::assertSame('unjudged', $answer['state']);
        self::assertStringContainsString('ownership [late-Sales, orders]', $answer['reasons'][0]);
    }

    #[Test]
    public function itKeepsASecondTemplatePossibleWhenTheFirstMayLoseItsOnlyWitness(): void
    {
        $policy = [
            'layers' => [
                ['name' => 'first-{m}', 'patterns' => ['App\\{m}\\Witness*', 'App\\*\\WitnessA'], 'match' => 'all', 'exclude' => ['implements' => ['\\Trusted']]],
                ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\WitnessB'], 'match' => 'all'],
                ['name' => 'orders', 'patterns' => ['App']],
                ['name' => 'other', 'patterns' => ['**']],
            ],
            'required_roots' => ['src' => ['orders']],
        ];
        $this->checkWitnesses($policy, 'WitnessA', true);
    }

    #[Test]
    public function itDoesNotAssumeATemplateExistsWhenAStaticLayerMayTakeItsWitness(): void
    {
        $policy = [
            'layers' => [
                ['name' => 'trusted', 'implements' => ['\\Trusted']],
                ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\WitnessB'], 'match' => 'all'],
                ['name' => 'orders', 'patterns' => ['App']],
                ['name' => 'other', 'patterns' => ['**']],
            ],
            'required_roots' => ['src' => ['orders']],
        ];
        $this->checkWitnesses($policy, 'WitnessB', false);
    }

    #[Test]
    public function itReplaysAnOutsideWitnessEvenForAnIndependentObservedRoot(): void
    {
        $section = [
            'layers' => [
                ['name' => 'trusted', 'implements' => ['\\Trusted']],
                ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\Witness'], 'match' => 'all'],
                ['name' => 'orders', 'patterns' => ['App']],
            ],
            'required_roots' => ['src' => ['orders']],
        ];
        $target = self::body('App\\Sales\\Target', 'src/Target.php');
        $witness = self::body('App\\Sales\\Witness', 'lib/Witness.php');
        $base = self::body('Base', 'lib/Base.php');
        $edges = [
            Dependency::ofKind($witness->declaration, $base->logical, DependencyType::Extends, Location::none()),
            Dependency::ofKind($base->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Trusted')), DependencyType::Implements, Location::none()),
        ];
        $evidence = new RequiredRootEvidence(['src' => true], ['src/Target.php' => 'analyzed'], []);
        $bodies = [$target, $witness, $base];
        self::assertSame(1, $this->judge($section, $evidence, $bodies, $edges)->evaluated);
        $bodies[] = self::body('Base', 'lib/Other.php');
        $answer = $this->judge($section, $evidence, $bodies, $edges, observed: [$target->logical->symbolPath])->answers[0];
        self::assertSame('unjudged', $answer['state']);
        self::assertStringContainsString('region-Sales', $answer['reasons'][0]);
    }

    #[Test]
    public function itKeepsTheOrdinaryAssignmentAndLetsAnIndependentWitnessSettlePlacement(): void
    {
        $section = [
            'layers' => [
                ['name' => 'trusted', 'implements' => ['\\Trusted']],
                ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\Witness*'], 'match' => 'all'],
                ['name' => 'orders', 'patterns' => ['App']],
            ],
            'required_roots' => ['src' => ['orders']],
        ];
        $one = self::body('App\\Sales\\WitnessA', 'lib/A.php');
        $two = self::body('App\\Sales\\WitnessB', 'lib/B.php');
        $target = self::body('App\\Sales\\Target', 'src/Target.php');
        $edge = Dependency::ofKind($one->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Unknown')), DependencyType::Extends, Location::none());
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], ['src/Target.php' => 'analyzed'], []);
        $graph = AdjacencyGraphBuilder::builder()->build([$edge], [$one, $target])->graph;
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));
        $policy->prepare($graph, [$one->logical->symbolPath, $target->logical->symbolPath]);
        $view = $policy->getPreparedConfiguration()?->get('default');
        self::assertNotNull($view);
        $class = $target->logical->symbolPath;
        self::assertSame(['region-Sales'], $view->registry()->possibleOwners($class));
        [$owners] = \Qualimetrix\Analysis\Policy\Architecture\View\ViewPlacement::placement($view, null);
        self::assertSame(['region-Sales', 'orders'], $owners($class));
        self::assertSame(['region-Sales'], $view->registry()->possibleOwners($class));
        $witnesses = $view->templates->placementClasses;
        self::assertNotNull($witnesses);
        $work = $witnesses()->contextFactory->work;
        self::assertNotNull($work);
        try {
            $work->reserve(4_000_001);
            self::fail('Expected the live witness budget to refuse excess work.');
        } catch (AssignmentLimit $failure) {
            self::assertSame(AssignmentLimit::WITNESS, $failure->getCode());
        }
        foreach ([[$one, $two], [$two, $one]] as $pair) {
            $answer = $this->judge($section, $evidence, [$target, ...$pair], [$edge])->answers[0];
            self::assertSame('evaluated', $answer['state']);
            self::assertCount(1, $answer['breaches']);
        }
    }

    /** @param array<string, mixed> $policy */
    private function checkWitnesses(array $policy, string $child, bool $trustedFails): void
    {
        $a = self::body('App\\Sales\\WitnessA', 'lib/A.php');
        $b = self::body('App\\Sales\\WitnessB', 'lib/B.php');
        $target = self::body('App\\Sales\\Target', 'src/Target.php');
        $first = self::body('Base', 'lib/First.php');
        $second = self::body('Base', 'lib/Second.php');
        $trusted = self::body('Trusted', 'lib/Trusted.php');
        $parent = Dependency::ofKind(($child === 'WitnessA' ? $a : $b)->declaration, $first->logical, DependencyType::Extends, Location::none());
        $implements = Dependency::ofKind($first->declaration, $trusted->logical, DependencyType::Implements, Location::none());
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], ['src/Target.php' => 'analyzed'], []);
        $bodies = [$a, $b, $target, $trusted];
        foreach ([
            [[$first], [$parent, $implements], (int) $trustedFails],
            [[$second], [$parent], (int) !$trustedFails],
            [[$first, $second], [$parent, $implements], null],
            [[$second, $first], [$parent, $implements], null],
            [[], [$parent], null],
        ] as [$bases, $edges, $errors]) {
            $answer = $this->judge($policy, $evidence, [...$bodies, ...$bases], $edges)->answers[0];
            self::assertSame($errors === null ? 'unjudged' : 'evaluated', $answer['state']);
            self::assertCount($errors ?? 0, $answer['breaches']);
            if ($errors === null) {
                self::assertStringContainsString('region-Sales', $answer['reasons'][0]);
            }
        }
    }

    #[Test]
    public function itPreservesTheKnownAbsenceOfAParentWhenATraitIsDuplicated(): void
    {
        $file = 'src/O.php';
        $order = self::body('Orders\\O', $file);
        $traits = [];
        foreach (['lib/A.php', 'lib/B.php'] as $path) {
            $traits[] = ClassLikeDeclaration::of(self::body('A', $path)->declaration, ClassType::Trait_, false, false);
        }
        $use = Dependency::ofKind($order->declaration, $traits[0]->logical, DependencyType::TraitUse, Location::none());
        $policy = self::POLICY;
        array_unshift($policy['layers'], ['name' => 'other', 'extends' => ['\\Other']]);
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], [$file => 'analyzed'], []);
        foreach ([$traits, array_reverse($traits)] as $pair) {
            $result = $this->judge($policy, $evidence, [$order, ...$pair], [$use]);
            self::assertTrue($result->complete);
            self::assertSame([], $result->answers[0]['breaches']);
        }
    }

    #[Test]
    public function itSeparatesReplacedProjectAndEffectiveObligations(): void
    {
        $changed = self::POLICY;
        $changed['layers'][0]['patterns'] = ['New'];
        $result = $this->judge($changed, new RequiredRootEvidence([], [], []), project: self::POLICY);
        self::assertSame(1, $result->skipped);
        self::assertSame([], $result->answers[0]['breaches']);
        self::assertTrue($result->answers[1]['obligation']->local);
        self::assertCount(1, $result->answers[1]['breaches']);
        $child = self::POLICY;
        $child['required_roots']['src/Billing'] = ['billing'];
        $nested = $this->judge($child, new RequiredRootEvidence([], [], []), project: self::POLICY);
        self::assertSame(['skipped', 'evaluated', 'evaluated'], array_column($nested->answers, 'state'));
        self::assertSame(0, $this->judge($child, null, project: [])->required);
        $this->expectException(ConfigurationRefusal::class);
        $this->judge($child, null, project: ['required_roots' => ['src' => ['billing']]]);
    }

    #[Test]
    public function itSharesTheEnvelopeWithDisplacedProjectAnswersButCountsIdenticalPolicyOnce(): void
    {
        $name = str_repeat('x', 360_000);
        $policy = ['layers' => [['name' => $name, 'patterns' => ['Orders']]], 'required_roots' => ['src' => [$name]]];
        $section = ArchitectureDocument::file($policy)->get('architecture');
        $config = ResolvedOptionsFixture::values(LayerDeclarationOptions::class, []);
        self::assertCount(1, LayerDeclarationOptions::fromDocument($config, $section, $section)->policyObligations());
        $policy['layers'][0]['patterns'] = ['Other'];
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('policy report budget');
        LayerDeclarationOptions::fromDocument($config, $section, ArchitectureDocument::file($policy)->get('architecture'));
    }

    #[Test]
    public function itBudgetsRepeatedViewNamesInExceptionSourcesAndStaleReports(): void
    {
        $exceptions = [];
        for ($i = 0; $i < 100; ++$i) {
            $exceptions["src/G$i.php"] = 'generated';
        }
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('policy report budget');
        $this->judge(['views' => [str_repeat('v', 2000) => self::POLICY + ['required_root_exceptions' => $exceptions]]], null);
    }

    #[Test]
    public function itChargesSerializedCopiesOfEachBreachBeforeRetainingIt(): void
    {
        $evidence = new RequiredRootEvidence(['src' => true], ['src/A.php' => 'omitted', 'src/B.php' => 'generated'], []);
        $answer = $this->judge(self::POLICY, $evidence, budget: new RootWork(reportBytes: 12_000))->answers[0];
        self::assertSame('unjudged', $answer['state']);
        self::assertCount(1, $answer['breaches']);
        self::assertStringContainsString('src/A.php', $answer['breaches'][0]['message']);
    }

    #[Test]
    public function itRefusesAnOversizedMandatoryAnswerBeforeExecution(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('policy report budget');
        $this->judge(self::POLICY + ['required_root_exceptions' => ['src/A.php' => str_repeat('x', 700_000)]], null);
    }

    #[Test]
    public function itKeepsPossibleAbsenceAndIndistinguishableBodiesUnjudged(): void
    {
        $body = self::body('App\\A', 'src/A.php');
        $parent = new LogicalClassPath(SymbolPath::fromClassFqn('Unknown'));
        $edge = Dependency::ofKind($body->declaration, $parent, DependencyType::Extends, Location::none());
        $policy = ['layers' => [['name' => 'trusted', 'implements' => ['\\Trusted']]], 'required_roots' => ['src' => ['trusted']]];
        $evidence = new RequiredRootEvidence(['src' => true], ['src/A.php' => 'analyzed'], []);
        $result = $this->judge($policy, $evidence, [$body], [$edge]);
        self::assertSame(1, $result->unjudged);
        self::assertStringContainsString('(unassigned)', $result->answers[0]['reasons'][0]);
        $ambiguous = $this->judge(self::POLICY, $evidence, [$body, $body]);
        self::assertSame(1, $ambiguous->unjudged);
        self::assertSame([], $ambiguous->answers[0]['breaches']);
    }

    #[Test]
    public function itDoesNotIndexDeclarationsOrExpandAgainWithoutAPendingCoordinate(): void
    {
        $graph = $this->createMock(DependencyGraphInterface::class);
        $graph->expects(self::never())->method('getClassLikeDeclarations');
        $graph->expects(self::never())->method('getDeclarationDependencies');
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph);
        $policy = self::POLICY;
        array_unshift($policy['layers'], ['name' => 'region-{m}', 'patterns' => ['{m}\\**']]);
        $view = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($policy))->views->get('default');
        $evidence = new RequiredRootEvidence(['src' => true], ['src/O.php' => 'analyzed'], []);
        self::assertSame([], RootAudit::validate(['default' => $view], $context, $evidence));
    }

    #[Test]
    public function itCannotCertifyADeepFileWhenItsParentGapLookupWasRefused(): void
    {
        $file = 'src/' . str_repeat('deep/', 17) . 'Bad.php';
        foreach (['omitted', 'analyzed'] as $state) {
            $evidence = new RequiredRootEvidence(['src' => true], [$file => $state, 'src/Other.php' => 'omitted'], ['elsewhere' => 'link']);
            $bodies = $state === 'analyzed' ? [self::body('Billing\Bad', $file)] : [];
            $complete = $this->judge(self::POLICY, $evidence, $bodies);
            self::assertCount(2, $complete->answers[0]['breaches']);
            $refused = $this->judge(self::POLICY, $evidence, $bodies, budget: new RootWork(), maxGapEntries: 0);
            self::assertSame(1, $refused->unjudged);
            self::assertCount(1, $refused->answers[0]['breaches']);
            self::assertStringContainsString('Other.php', $refused->answers[0]['breaches'][0]['message']);
            self::assertStringContainsString('Bad.php', $refused->answers[0]['reasons'][0]);
        }
    }

    #[Test]
    public function itJudgesEveryDirectoryAndOmissionBeforeIndexingSupportingDeclarations(): void
    {
        $missing = self::POLICY;
        $missing['required_roots'] = ['gone' => ['billing']];
        $views = ['layout' => $missing, 'modules' => self::POLICY];
        $evidence = new RequiredRootEvidence(['.' => true, 'src' => true], ['src/A.php' => 'omitted', 'src/B.php' => 'analyzed'], []);
        $bodies = [self::body('Orders\B', 'src/B.php')];
        for ($i = 0; $i < 20; ++$i) {
            $bodies[] = self::body('Lib\C' . $i, "lib/C$i.php");
        }
        foreach ([$views, array_reverse($views)] as $ordered) {
            $result = $this->judge(['views' => $ordered], $evidence, $bodies, budget: new RootWork(entries: 20));
            $messages = implode("\n", array_column(array_merge(...array_column($result->answers, 'breaches')), 'message'));
            self::assertStringContainsString('required directory is missing', $messages);
            self::assertStringContainsString('src/A.php', $messages);
            self::assertSame(1, $result->unjudged);
            self::assertSame(1, $result->evaluated);
        }
    }

    #[Test]
    public function itStopsInventoryAndPendingPlacementAfterTheSharedBudgetRefusesAView(): void
    {
        // After the long key is refused, the remaining bytes could still pay for
        // the first view's placement if the refusal were lost between phases.
        $long = str_repeat('deep/', 2000) . 'end';
        $large = self::POLICY;
        $large['required_roots'] = [$long => ['orders']];
        $section = ['views' => ['first' => self::POLICY, 'large' => $large, 'repeat' => $large, 'last' => self::POLICY]];
        $file = 'src/A.php';
        $evidence = new RequiredRootEvidence(['src' => true, $long => true], [$file => 'analyzed', 'src/M.php' => 'omitted'], []);
        $bodies = [self::body('Billing\\A', $file)];
        $refused = $this->judge($section, $evidence, $bodies, budget: new RootWork(bytes: 9000));
        self::assertSame(4, $refused->unjudged);
        foreach ($refused->answers as $answer) {
            self::assertSame(['Assignment byte budget exhausted.'], $answer['reasons']);
        }
        self::assertCount(1, $refused->answers[0]['breaches']);
        self::assertStringContainsString('src/M.php', $refused->answers[0]['breaches'][0]['message']);
        self::assertSame([], $refused->answers[3]['breaches']);
        $complete = $this->judge($section, $evidence, $bodies);
        self::assertTrue($complete->complete);
        self::assertCount(2, $complete->answers[0]['breaches']);
        self::assertCount(2, $complete->answers[3]['breaches']);
    }

    #[Test]
    public function itPreservesEarlierErrorsOnExhaustionAndSkipsDisabledCoordinates(): void
    {
        $evidence = new RequiredRootEvidence(['src' => true], ['src/A.php' => 'omitted', 'src/B.php' => 'generated'], []);
        $result = $this->judge(self::POLICY, $evidence, budget: new RootWork(3, 10_000));
        self::assertSame(1, $result->unjudged);
        self::assertStringContainsString('work units', $result->answers[0]['reasons'][0]);
        $small = $this->judge(self::POLICY, $evidence, budget: new RootWork(bytes: 1));
        self::assertStringContainsString('byte budget', $small->answers[0]['reasons'][0]);
        self::assertCount(1, $result->answers[0]['breaches']);
        $limited = $this->judge(self::POLICY, $evidence, budget: new RootWork(reportBytes: 1));
        self::assertSame(1, $limited->unjudged);
        self::assertStringContainsString('report budget', $limited->answers[0]['reasons'][0]);
        self::assertSame([], $limited->answers[0]['breaches']);
        $disabled = $this->judge(self::POLICY, $evidence, omission: 'disabled');
        self::assertSame(1, $disabled->skipped);
        self::assertSame([], $disabled->answers[0]['breaches']);
    }

    private static function body(string $name, string $file, int $rank = 0): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString($file), DeclarationOrdinal::fromRank($rank));
        return ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
    }

    /**
     * @param array<string, mixed> $section
     * @param list<ClassLikeDeclaration> $bodies
     * @param list<Dependency> $edges
     * @param array<string, mixed>|null $project
     * @param list<SymbolPath> $observed
     */
    private function judge(
        array $section,
        ?RequiredRootEvidence $evidence,
        array $bodies = [],
        array $edges = [],
        ProjectScopeJudgement $scope = new ProjectScopeJudgement(),
        ?array $project = null,
        ?RootWork $budget = null,
        ?string $omission = null,
        int $maxGapEntries = RootGaps::MAX_ENTRIES,
        array $observed = [],
    ): PolicyCoverage {
        $owner = LayerDeclarationValidator::producerRuleName();
        $document = ArchitectureDocument::file($section);
        $options = LayerDeclarationOptions::fromDocument(
            ResolvedOptionsFixture::values(LayerDeclarationOptions::class, []),
            $project === [] ? null : ArchitectureDocument::file($project ?? $section)->get('architecture'),
            $document->get('architecture'),
        );
        $seed = (new ResolvedRuleOptions([$owner => $options], []))->policySeed(static fn() => $omission);
        self::assertNotNull($seed);
        $session = new PopulationSession(static fn(): bool => true);
        $session->trackPolicy($seed, static fn(): bool => true);
        $ledger = $session->policy;
        self::assertNotNull($ledger);
        $ledger->enterValidator($owner, [ArchitectureChannels::REQUIRED_ROOT]);
        $graph = AdjacencyGraphBuilder::builder()->build($edges, $bodies)->graph;
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved($document));
        $binding = $policy->prepare($graph, array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies));
        if ($evidence !== null) {
            $policy->finishRequiredRoots($binding, $evidence);
        }
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, projectScope: $scope, populationSession: $session);
        $off = static fn() => new LayerDeclarationOptions(false);
        $collector = new LayerEvidenceCollector($off, $off, static fn() => $options, $policy, $off, $off, $off);
        $views = [];
        foreach ($collector->collect($context) as $name => $facts) {
            $views[$name] = $facts->architecture;
            foreach ($observed as $path) {
                $facts->architecture->registry()->contextFactory->build($path);
            }
        }
        $findings = $budget === null ? (new LayerDeclarationValidator($collector))->validate($context)
            : RootAudit::validate($views, $context, $evidence, $budget, $maxGapEntries);
        $ledger->verifyValidator($findings);
        return $ledger->freeze();
    }
}
