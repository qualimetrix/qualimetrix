<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\StaleRootException;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RunCoverage;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleaner;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectTreeQueryInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\LayerVerdicts;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Fixtures\CeilingStageFixtures;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubRuleCoverage;

#[CoversClass(LayerDeclarationRule::class)]
#[CoversClass(StaleRootException::class)]
final class StaleRootExceptionTest extends TestCase
{
    use CeilingStageFixtures;

    private const string CODE = ArchitectureChannels::STALE_ROOT_EXCEPTION;
    private const string FILE = 'src/B/β.php';
    private const array DIRECTORIES = ['.' => true, 'src' => true, 'src/B' => true];

    #[Test]
    public function itIdentifiesTheExceptionByViewDeepestRootAndFileAcrossChangesOfReasonAndStatus(): void
    {
        $views = ['api' => self::view([self::FILE => 'old']), 'roles' => self::view([self::FILE => 'generated'])];
        [$absent] = self::judge($views, new RequiredRootEvidence(['.' => true], [], []));
        self::assertCount(2, $absent);
        self::assertSame(['api', 'roles'], array_map(static fn(Finding $f) => $f->view(), $absent));
        self::assertNotSame($absent[0]->getFingerprint(), $absent[1]->getFingerprint());
        self::assertSame(Severity::Warning, $absent[0]->severity);
        self::assertSame(SymbolLevel::Project, $absent[0]->level());
        self::assertStringContainsString('absent', $absent[0]->message);
        self::assertStringContainsString('qmx.yaml: old', $absent[0]->message);
        self::assertStringNotContainsString('/project/', $absent[0]->message);

        $views = ['api' => self::view([self::FILE => 'new'])];
        $evidence = new RequiredRootEvidence(self::DIRECTORIES, [self::FILE => 'analyzed'], []);
        [$resumed] = self::judge($views, $evidence);
        self::assertStringContainsString('already analysed', $resumed[0]->message);
        self::assertSame($absent[0]->getFingerprint(), $resumed[0]->getFingerprint());
        unset($views['api']['required_roots']['src/B']);
        [$parent] = self::judge($views, $evidence);
        self::assertNotSame($resumed[0]->getFingerprint(), $parent[0]->getFingerprint());
    }

    #[Test]
    public function itWithholdsEveryConfiguredOccurrenceEvenBeyondTheExampleLimit(): void
    {
        $files = array_map(static fn(int $i): string => "src/B/$i.php", range(1, 7));
        $views = ['api' => self::view(array_fill_keys($files, 'legacy'))];
        $stable = new RequiredRootEvidence(self::DIRECTORIES, array_fill_keys($files, 'analyzed'), []);
        [$warnings] = self::judge($views, $stable);
        $keys = array_map(static fn(Finding $f) => $f->occurrenceKey?->value, $warnings);
        self::assertCount(7, array_unique($keys));
        foreach ([
            [null, false, true],
            [new RequiredRootEvidence([], [], []), false, true],
            [new RequiredRootEvidence(self::DIRECTORIES, [], ['.' => 'unknown']), false, true],
            [new RequiredRootEvidence(self::DIRECTORIES, $stable->files, ['src' => 'changed']), false, true],
            [$stable, true, true],
            [$stable, false, false],
        ] as [$survey, $changed, $complete]) {
            [$current, $population] = self::judge($views, $survey, $changed, $complete);
            self::assertSame([], $current);
            self::assertSame($keys, array_column($population->withheldValues(), 'occurrence'));
            self::assertSame('configured-root-exception', $population->abstentions()[0]->unit);
            self::assertCount(5, $population->abstentions()[0]->examples);
            self::assertSame([], $population->judgedLimitChannels());
        }
    }

    #[Test]
    public function itJudgesIndependentFilesBesideAnUnknownFileAndAChangedDirectory(): void
    {
        $files = [self::FILE => 'legacy', 'src/B/Foo.php' => 'generated', 'src/BC.php' => 'moved'];
        $survey = new RequiredRootEvidence(self::DIRECTORIES, [self::FILE => 'analyzed'], [self::FILE => 'inspection failed', 'src/BC' => 'changed']);
        [$warnings, $population] = self::judge(['api' => self::view($files)], $survey);
        self::assertCount(2, $warnings);
        self::assertSame([self::FILE], array_column($population->withheldValues(), 'pattern'));
        self::assertSame(['architecture.views.api.required_root_exceptions'], array_column($population->withheldValues(), 'option'));
        self::assertSame(2, $population->judgedCount());
    }

    #[Test]
    public function itProtectsOnlyUnknownEntriesThroughTheCeilingCleanupAndUpdate(): void
    {
        $old = [self::FILE => 'generated', 'src/BC.php' => 'legacy', 'src/C.php' => 'removed', 'src/D.php' => 'generated'];
        [$warnings] = self::judge(['api' => self::view($old)], new RequiredRootEvidence(self::DIRECTORIES, [], []));
        $baseline = self::baselineOf(array_map(static fn(Finding $f) => self::occurrenceEntry($f, 1), $warnings));
        unset($old['src/C.php']);
        [$current, $population] = self::judge(['api' => self::view($old)], new RequiredRootEvidence(
            self::DIRECTORIES,
            [self::FILE => 'analyzed', 'src/BC.php' => 'omitted', 'src/D.php' => 'generated'],
            ['src/B' => 'unstable'],
        ));
        self::assertSame([], $current);
        self::assertSame(2, $population->judgedCount());
        self::assertSame([], $population->channelsWithDataGaps(ArchitectureChannels::GRAPH_GAP_CHANNELS));
        $run = StubRuleCoverage::completeFor($baseline);
        $coverage = new RunCoverage(
            $run->scope,
            $run->analysis,
            $run->exclusions,
            $run->universe,
            $run->psr4Roots,
            self::createStub(ProjectTreeQueryInterface::class),
            $run->subjectCoverage->withWithheldValues($population->withheldValues()),
        );
        $registry = new StubChannelDeclarationRegistry(LayerDeclarationRule::channelDeclarations());
        $outcome = (new BaselineCeilingStage($baseline, $registry, $coverage, []))->judgeAll($current);
        [$unknown, $omitted, $retired, $generated] = $baseline->entries;
        self::assertSame('configured-value-unjudged', $outcome->reasonFor($unknown->identity));
        self::assertSame([$omitted, $retired, $generated], $outcome->staleEntries);
        $clock = new FixedClock();
        $candidates = (new BaselineCleaner($clock))->candidates($baseline, $current, $registry, [], $coverage);
        self::assertEquals([$omitted->selector(), $retired->selector(), $generated->selector()], array_column($candidates, 'selector'));
        $updated = (new BaselineUpdater($registry, $clock))->updateRemovingStale($baseline, $current, $coverage, []);
        self::assertSame([$unknown], $updated->baseline->entries);
    }

    #[Test]
    public function itWithholdsTheChannelIfTheRosterCannotBeEnumerated(): void
    {
        $sites = [['view' => 'api', 'root' => 'src', 'file' => self::FILE, 'option' => 'required_root_exceptions', 'reason' => 'legacy', 'source' => 'qmx.yaml']];
        foreach ([[0, 10000], [10, 1]] as [$items, $bytes]) {
            $session = new PopulationSession(static fn(): bool => true);
            $context = (new AnalysisContext(new InMemoryMetricRepository()))->withPopulationTrace($session);
            $audit = new StaleRootException(StaleRootException::declaration(), $items, $bytes);
            self::assertSame([], $audit->findings($context, $sites, new RequiredRootEvidence(self::DIRECTORIES, [], [])));
            self::assertFalse($audit->requested($context));
            $population = $session->freeze();
            self::assertSame([self::CODE], $population->channelsWithDataGaps(ArchitectureChannels::GRAPH_GAP_CHANNELS));
            self::assertSame('invocation', $population->abstentions()[0]->unit);
        }
    }

    /**
     * @param array<string, string> $files
     *
     * @return array<string, mixed>
     */
    private static function view(array $files): array
    {
        return [
            'layers' => [['name' => 'app', 'patterns' => ['App']]],
            'required_roots' => ['src' => ['app'], 'src/B' => ['app']],
            'required_root_exceptions' => $files,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $views
     *
     * @return array{list<Finding>, JudgedPopulation}
     */
    private static function judge(array $views, ?RequiredRootEvidence $evidence, bool $changed = false, bool $complete = true): array
    {
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['views' => $views])));
        $graph = AdjacencyGraphBuilder::empty();
        $binding = $policy->prepare($graph, []);
        if ($evidence !== null) {
            $policy->finishRequiredRoots($binding, $evidence);
        }
        $session = new PopulationSession(static fn(string $producer, FindingChannel $channel): bool => $channel->code === self::CODE);
        $scope = new ProjectScopeJudgement(projectSources: ['changed' => $changed, 'covered' => true]);
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, projectScope: $scope, collectionComplete: $complete);
        $findings = (new LayerVerdicts(new LayerViolationOptions(), $policy))->analyze($context->withPopulationTrace($session));

        return [array_values(array_filter($findings, static fn(Finding $f) => $f->code === self::CODE)), $session->freeze()];
    }
}
