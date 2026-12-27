<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\ModularOwnership;

use FilesystemIterator;
use LogicException;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ArchitectureInternalTopologyTest extends TestCase
{
    /** @var list<string> */
    private const array ARCHITECTURE_DECLARATIONS = [
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Mismatch',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Objection',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\PolicyExpectationsInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\AnswerVocabulary',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\PackageTypes',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\AuthoredExpectation',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseBuilder',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseComparison',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseLinks',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseNames',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\EntryReader',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\EntrySpot',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\ExpectedAnswers',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\HypotheticalPolicy',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\LinkSite',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\Placeholders',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\PolicyExpectations',
        'Qualimetrix\Analysis\Policy\Architecture\Expectation\StatedFacts',

        'Qualimetrix\Analysis\Policy\Architecture\Contract\EntryPointRequirement',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\EntryReach',
        'Qualimetrix\Analysis\Policy\Architecture\EntryPoint\EntryCriteria',
        'Qualimetrix\Analysis\Policy\Architecture\EntryPoint\UnreachedDeclarationOptions',
        'Qualimetrix\Analysis\Policy\Architecture\EntryPoint\UnreachedDeclarationRule',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\EntryAssignments',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\ReachEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\ReachPopulation',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenReachOptions',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenReachRule',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenRoutes',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\RouteBoundaries',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\RouteEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\RoutePosition',
        'Qualimetrix\Analysis\Policy\Architecture\Reach\RouteScope',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentAnswers',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentPatterns',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentInput',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\ContextRecords',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\InstanceRecords',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\LayerRecords',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\MembershipRecords',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\PermissionRecords',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\ViewRecords',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\AssignmentMismatch',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\InstalledFacts',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\CapturePatternCompiler',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementPreparationInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\Assignments',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\Comparison',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\ComparisonResult',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\NewObservation',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeOptions',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeRule',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\MovementPreparation',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\MovementResults',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationOptions',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationRule',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventPopulation',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventText',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\HeadSites',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\DeclarationIndex',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\Pairing',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingBasis',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingOrigin',
        'Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingResult',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleRule',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleFinding',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation\CycleExplanation',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation\ViewCycles',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\CycleComponent',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\CycleIndex',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\Direction',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\GroupGraph',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\PairTally',
        'Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\ReturnPaths',
        'Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessFinding',
        'Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakFinding',
        'Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions',
        'Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions',
        'Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessRule',
        'Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakRule',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\ViewRefinementDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\ClassEvidenceTally',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceTally',
        'Qualimetrix\Analysis\Policy\Architecture\LayerEdge\AbstractLayerEdgeRule',
        'Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeAdvice',
        'Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeOptions',
        'Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeFinding',
        'Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\AllowAliasExpander',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\AllowValidator',
        'Qualimetrix\Analysis\Policy\Architecture\View\AssignmentSchedule',
        'Qualimetrix\Analysis\Policy\Architecture\View\NamedView',
        'Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding',
        'Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition',
        'Qualimetrix\Analysis\Policy\Architecture\View\ViewSet',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureSection',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\CaptureBinding',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\CarriedValueForm',
        'Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\CoverageValidator',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\DuplicatePatternRejector',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\ExactAllowCycleValidator',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\ExcludeBlockValidator',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\InvalidSelectorException',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\LayerCriterionNormalizer',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\LayersValidator',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\LongFormAllowEntryNormalizer',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\ReachValidator',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\ParseCapturedState',
        'Qualimetrix\Analysis\Policy\Architecture\Configuration\SectionSpot',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\SelectorKind',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\SelectorSegment',
        'Qualimetrix\Analysis\Policy\Architecture\Allow\WildcardSelfAllowDetector',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface',
        'Qualimetrix\Analysis\Policy\Architecture\Contract\UnassignedClassLayerRequirementInterface',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentReference',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentRows',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\CriterionAlternatives',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\LayerExplanation',
        'Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\ViewAssignment',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\DeclaredLayerReachability',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\DoubtedAssignmentDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerOverlapDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\PotentialShadowDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\TemplateInstanceDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\UnmatchedExcludeDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\UnmatchedTypeDiagnostic',
        'Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerRoutingGuidance',
        'Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationFinding',
        'Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions',
        'Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule',
        'Qualimetrix\Analysis\Policy\Architecture\LayerEdge\OwnedLayerTargets',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\AnalysedDeclarations',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Ancestry',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ContextCoverage',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\DeclarationRelationIndex',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\DeclarationRelations',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ImplicitStringability',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\NameSpellingIndex',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\CriteriaEvaluation',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionListValidator',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionResult',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerInstantiator',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\WitnessTally',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\InvalidLayerDefinitionException',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\KnownTypes',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Encapsulation',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowVerdict',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipResult',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\NamedType',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\PatternScope',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\ShadowExemption',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeJudgement',
        'Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeOccurrence',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\ClassEvidenceWalk',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\ClassWalkEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\DiagnosticSampleList',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeWalkEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEdge',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceTally',
        'Qualimetrix\Analysis\Policy\Architecture\Observation\ShadowedClass',
        'Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassLayerRequirement',
        'Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassMode',
        'Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions',
        'Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassRule',
        'Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassSummary',
    ];

    /** @var array<string, list<string>> */
    private const array ALLOWED = [
        'Contract' => [],
        'Allow' => ['Contract'],
        'Layer' => ['Contract', 'Allow'],
        'Layer/Expansion' => ['Contract', 'Allow', 'Layer'],
        'View' => ['Contract', 'Allow', 'Layer', 'Layer/Expansion'],
        'Configuration' => ['Contract', 'Allow', 'Layer', 'View'],
        'LayerAssignment' => ['Contract', 'View', 'Layer'],
        'Expectation' => ['Contract', 'ArchitecturePolicy', 'View', 'Layer'],
        'EntryPoint' => ['Contract', 'Layer', 'View', 'Observation'],
        'Reach' => ['Contract', 'Allow', 'Layer', 'View', 'Observation'],
        'LayerAssignment/Records' => ['Contract', 'View', 'Layer', 'LayerAssignment', 'Allow', 'Layer/Expansion'],
        'ArchitecturePolicy' => ['Contract', 'Configuration', 'View', 'Layer', 'LayerAssignment', 'Movement'],
        'Movement' => ['Contract', 'View', 'Movement/Pairing', 'Movement/Comparison', 'Movement/Publication'],
        'Movement/Comparison' => ['Contract', 'Movement/Pairing', 'View'],
        'Movement/Publication' => ['Movement/Comparison', 'Movement/Pairing'],
        'Movement/Pairing' => [],
        'GroupCycle/Topology' => [],
        'GroupCycle/Explanation' => ['GroupCycle/Topology'],
        'GroupCycle' => ['Contract', 'LayerEdge'],
        'Observation' => ['Contract', 'ArchitecturePolicy', 'View', 'Layer', 'GroupCycle/Topology', 'GroupCycle/Explanation'],
        'LayerEdge' => ['Contract', 'Layer', 'Observation'],
        'LayerViolation' => ['Contract', 'View', 'Layer', 'Observation', 'LayerEdge'],
        'InternalAccess' => ['Contract', 'LayerEdge'],
        'ContractLeak' => ['Contract', 'LayerEdge'],
        'LayerDeclaration' => ['Contract', 'View', 'Layer', 'Observation'],
        'UnassignedClass' => ['Contract', 'Configuration', 'Observation'],
    ];

    #[Test]
    public function itValidatesEveryMaterializedArchitectureDeclarationAgainstTheFrozenZoneDag(): void
    {
        $targets = ModularArchitectureManifest::read()['declarations'];
        $expected = array_filter(
            $targets,
            static fn(mixed $target): bool => \is_array($target) && ($target['owner'] ?? null) === 'Analysis.Policy.Architecture',
        );
        $declarations = array_keys($expected);
        sort($declarations, \SORT_STRING);
        $declared = self::ARCHITECTURE_DECLARATIONS;
        sort($declared, \SORT_STRING);
        self::assertSame($declared, $declarations);

        $resolvedArchitecturePolicy = $targets['Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface'];
        self::assertIsArray($resolvedArchitecturePolicy);
        self::assertSame('Contract', $this->zoneForPath($resolvedArchitecturePolicy['path']));
        self::assertSame('contract', $resolvedArchitecturePolicy['visibility']);
        self::assertSame('Analysis.Policy.Architecture', $resolvedArchitecturePolicy['owner']);

        foreach ($expected as $fqcn => $target) {
            $path = ModularArchitectureManifest::repositoryRoot() . '/' . $target['path'];
            self::assertFileExists($path, $fqcn);
            $sourceZone = $this->zoneForPath($target['path']);
            self::assertSame(
                [],
                $this->disallowedDependencies(
                    $sourceZone,
                    $this->architectureDependencies((string) file_get_contents($path), $fqcn),
                ),
                $fqcn . ' has a forbidden Architecture zone dependency.',
            );
        }
    }

    #[Test]
    public function itRejectsInjectedReverseAndUnknownCrossZoneEdgesWithoutWildcardWidening(): void
    {
        $allowValue = 'Qualimetrix\\Analysis\\Policy\\Architecture\\Allow\\AllowTarget';
        self::assertSame('Allow', $this->zoneForFqcn($allowValue));
        self::assertSame([], $this->disallowedDependencies('Layer', [$allowValue]));

        $configurationOperations = [
            'Qualimetrix\\Analysis\\Policy\\Architecture\\Configuration\\AllowValidator',
            'Qualimetrix\\Analysis\\Policy\\Architecture\\Configuration\\ArchitectureConfigurationFactory',
        ];
        self::assertSame($configurationOperations, $this->disallowedDependencies('Layer', $configurationOperations));
        self::assertSame($configurationOperations, $this->disallowedDependencies('Layer/Expansion', $configurationOperations));
        $binding = ['Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding'];
        self::assertSame($binding, $this->disallowedDependencies('Layer/Expansion', $binding));

        self::assertNotContains('ArchitecturePolicy', self::ALLOWED['Layer']);
        self::assertNotContains('Layer/Expansion', self::ALLOWED['Configuration']);
        self::assertNotContains('LayerViolation', self::ALLOWED['Observation']);
        self::assertArrayNotHasKey('*', self::ALLOWED);
        foreach (self::ALLOWED as $allowed) {
            self::assertNotContains('*', $allowed);
        }

        $inlineDependencies = $this->architectureDependencies(
            '<?php new \\Qualimetrix\\Analysis\\Policy\\Architecture\\ArchitecturePolicy();',
            'Qualimetrix\\Analysis\\Policy\\Architecture\\Layer\\Probe',
        );
        self::assertSame(
            ['Qualimetrix\\Analysis\\Policy\\Architecture\\ArchitecturePolicy'],
            $inlineDependencies,
        );
        self::assertSame($inlineDependencies, $this->disallowedDependencies('Layer', $inlineDependencies));
        self::assertSame($inlineDependencies, $this->disallowedDependencies('Movement', $inlineDependencies));

        $observationReverse = $this->architectureDependencies(
            '<?php use Qualimetrix\\Analysis\\Policy\\Architecture\\LayerViolation\\LayerViolationOptions; function probe(LayerViolationOptions $options): void {}',
            'Qualimetrix\\Analysis\\Policy\\Architecture\\Observation\\Probe',
        );
        self::assertSame(
            ['Qualimetrix\\Analysis\\Policy\\Architecture\\LayerViolation\\LayerViolationOptions'],
            $observationReverse,
        );
        self::assertSame($observationReverse, $this->disallowedDependencies('Observation', $observationReverse));

        $groupedDependencies = $this->architectureDependencies(
            '<?php use Qualimetrix\\Analysis\\Policy\\Architecture\\Layer\\{Expansion\\LayerExpansionStage as Stage}; new Stage();',
            'Qualimetrix\\Analysis\\Policy\\Architecture\\Configuration\\Probe',
        );
        self::assertSame(
            ['Qualimetrix\\Analysis\\Policy\\Architecture\\Layer\\Expansion\\LayerExpansionStage'],
            $groupedDependencies,
        );
        self::assertSame($groupedDependencies, $this->disallowedDependencies('Configuration', $groupedDependencies));

        $aliasedUnknown = $this->architectureDependencies(
            '<?php use Qualimetrix\\Analysis\\Policy\\Architecture\\Future\\Thing as Alias; new Alias();',
            'Qualimetrix\\Analysis\\Policy\\Architecture\\Contract\\Probe',
        );
        self::assertSame(['Qualimetrix\\Analysis\\Policy\\Architecture\\Future\\Thing'], $aliasedUnknown);
        self::assertSame($aliasedUnknown, $this->disallowedDependencies('Contract', $aliasedUnknown));
    }

    #[Test]
    public function itLeavesNoValidationNamespaceOrDirectoryInTheArchitectureLeaf(): void
    {
        $root = ModularArchitectureManifest::repositoryRoot() . '/src/Analysis/Policy/Architecture';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertStringNotContainsString('/Validation/', $file->getPathname());
            if ($file->getExtension() === 'php') {
                self::assertStringNotContainsString('\\Validation\\', (string) file_get_contents($file->getPathname()));
            }
        }
    }

    private function zoneForPath(string $path): string
    {
        return match (true) {
            str_contains($path, '/Contract/') => 'Contract',
            str_contains($path, '/Expectation/') => 'Expectation',
            str_contains($path, '/EntryPoint/') => 'EntryPoint',
            str_contains($path, '/Reach/') => 'Reach',
            str_contains($path, '/View/') => 'View',
            str_contains($path, '/Allow/') => 'Allow',
            str_contains($path, '/Layer/Expansion/') => 'Layer/Expansion',
            str_contains($path, '/LayerAssignment/Records/') => 'LayerAssignment/Records',
            str_contains($path, '/LayerAssignment/') => 'LayerAssignment',
            str_contains($path, '/Observation/') => 'Observation',
            str_contains($path, '/LayerEdge/') => 'LayerEdge',
            str_contains($path, '/LayerViolation/') => 'LayerViolation',
            str_contains($path, '/Movement/Pairing/') => 'Movement/Pairing',
            str_contains($path, '/Movement/Comparison/') => 'Movement/Comparison',
            str_contains($path, '/Movement/Publication/') => 'Movement/Publication',
            str_contains($path, '/Movement/') => 'Movement',
            str_contains($path, '/GroupCycle/Topology/') => 'GroupCycle/Topology',
            str_contains($path, '/GroupCycle/Explanation/') => 'GroupCycle/Explanation',
            str_contains($path, '/GroupCycle/') => 'GroupCycle',
            str_contains($path, '/InternalAccess/') => 'InternalAccess',
            str_contains($path, '/ContractLeak/') => 'ContractLeak',
            str_contains($path, '/LayerDeclaration/') => 'LayerDeclaration',
            str_contains($path, '/UnassignedClass/') => 'UnassignedClass',
            str_ends_with($path, '/ArchitecturePolicy.php') => 'ArchitecturePolicy',
            str_contains($path, '/Configuration/') => 'Configuration',
            str_contains($path, '/Layer/') => 'Layer',
            default => throw new LogicException('Unknown Architecture zone for ' . $path),
        };
    }

    private function zoneForFqcn(string $fqcn): string
    {
        return $this->zoneForPath('src/' . str_replace('\\', '/', substr($fqcn, \strlen('Qualimetrix\\'))) . '.php');
    }

    /**
     * @param list<string> $dependencies
     *
     * @return list<string>
     */
    private function disallowedDependencies(string $sourceZone, array $dependencies): array
    {
        $disallowed = [];
        foreach ($dependencies as $dependency) {
            try {
                $targetZone = $this->zoneForFqcn($dependency);
            } catch (LogicException) {
                $disallowed[] = $dependency;
                continue;
            }
            if ($targetZone !== $sourceZone && !\in_array($targetZone, self::ALLOWED[$sourceZone], true)) {
                $disallowed[] = $dependency;
            }
        }

        return $disallowed;
    }

    /** @return list<string> */
    private function architectureDependencies(string $source, string $declaration): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
        if ($nodes === null) {
            throw new LogicException('Unable to parse Architecture source.');
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $collector = new class extends NodeVisitorAbstract {
            /** @var array<string, true> */
            public array $dependencies = [];

            public function enterNode(Node $node): null
            {
                if ($node instanceof GroupUse) {
                    foreach ($node->uses as $use) {
                        $this->dependencies[$node->prefix->toString() . '\\' . $use->name->toString()] = true;
                    }
                } elseif ($node instanceof Use_) {
                    foreach ($node->uses as $use) {
                        $this->dependencies[$use->name->toString()] = true;
                    }
                } elseif ($node instanceof Name) {
                    $resolved = $node->getAttribute('resolvedName');
                    if ($resolved instanceof Name) {
                        $this->dependencies[$resolved->toString()] = true;
                    } elseif ($node->isFullyQualified()) {
                        $this->dependencies[$node->toString()] = true;
                    }
                }

                return null;
            }
        };
        $traverser->addVisitor($collector);
        $traverser->traverse($nodes);

        $prefix = 'Qualimetrix\\Analysis\\Policy\\Architecture\\';
        $result = [];
        foreach (array_keys($collector->dependencies) as $fqcn) {
            if ($fqcn !== $declaration && str_starts_with($fqcn, $prefix)) {
                $result[] = $fqcn;
            }
        }
        sort($result, \SORT_STRING);

        return $result;
    }

}
