<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RequiredRootSource;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\StaleRootException;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Reports observed gaps between declared layer criteria and their effects.
 *
 * @phpstan-import-type ExceptionSite from StaleRootException
 */
final class LayerDeclarationRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;

    public const string DESCRIPTION = 'Reports declared layer criteria whose observed effects differ from the declaration.';
    public const string DOCS_PAGE = 'rules/architecture/coverage.md';
    public const int REMEDIATION_MINUTES = 15;
    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    public function __construct(RuleOptionsInterface $options, private readonly LayerEvidenceCollector $evidence)
    {
        parent::__construct($options);
    }

    /** @return class-string<LayerDeclarationOptions> */
    public static function getOptionsClass(): string
    {
        return LayerDeclarationOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [
            ArchitectureChannels::STALE_ROOT_EXCEPTION => StaleRootException::declaration(),
            ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Reports a layer\'s exclude clause that removed no class while the layer\'s own criteria matched some.')
                ->withGates(new PopulationGate('namespace-scope', new FindingChannel(ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME), SymbolLevel::Project, 'declared-exclude-clause', new ContextGuard('namespaceClaimsJudged'), 'Namespace absence cannot be judged.'), ...UnmatchedExcludeDiagnostic::populationGates()),
            ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Counts the symbols whose layer assignment is in doubt because a layer criterion could not be answered about them.'),
            ArchitectureChannels::LAYER_OVERLAP_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Reports classes taken from a reachable non-pattern layer by an earlier layer.'),
            ArchitectureChannels::UNMATCHED_TYPE_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Reports an authored layer type that the complete run did not meet.')->withGates(...UnmatchedTypeDiagnostic::populationGates()),
        ];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        $views = $this->evidence->collect($context);
        $declarations = self::channelDeclarations();
        $exceptions = new StaleRootException($declarations[ArchitectureChannels::STALE_ROOT_EXCEPTION]);
        $findings = [];
        foreach ($views as $evidence) {
            array_push($findings, ...self::forView($context, $evidence, $declarations));
            if ($evidence->architecture->declarations->requiredRoots->exceptions !== [] && $exceptions->requested($context)) {
                array_push($findings, ...$exceptions->findings($context, self::exceptions($evidence), $this->evidence->requiredRoots($context)));
            }
        }
        return $findings;
    }

    /** @return iterable<ExceptionSite> */
    private static function exceptions(LayerEvidence $evidence): iterable
    {
        $view = $evidence->architecture;
        $policy = $view->declarations->requiredRoots;
        $option = $view->sectionPath('required_root_exceptions');
        foreach ($policy->exceptions as $file => $reason) {
            $root = $policy->deepestRoot($file);
            \assert($root !== null);
            $source = $policy->exceptionSources[$file] ?? null;
            yield [
                'view' => $view->name(),
                'root' => $root,
                'file' => $file,
                'option' => $option,
                'reason' => $reason,
                'source' => $source === null ? $option : RequiredRootSource::label($source) . ($source->line === null ? '' : ':' . $source->line),
            ];
        }
    }

    /**
     * @param array<string, ChannelDeclaration> $declarations
     *
     * @return list<Finding>
     */
    private static function forView(AnalysisContext $context, LayerEvidence $evidence, array $declarations): array
    {
        $view = $evidence->architecture->name();
        $doubted = ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME;
        $overlap = ArchitectureChannels::LAYER_OVERLAP_DIAGNOSTIC_NAME;
        $context->admit(self::NAME, new FindingChannel($doubted), SymbolLevel::Project, PopulationIdentity::selector($view, 'project'), $declarations[$doubted], []);
        foreach ($evidence->architecture->registry()->layerNames() as $later) {
            foreach ($evidence->lostByPrecedence($later) as $pair) {
                $context->admit(self::NAME, new FindingChannel($overlap), SymbolLevel::Project, PopulationIdentity::selector(json_encode([$view, $later, $pair['earlier']], \JSON_THROW_ON_ERROR), 'precedence-pair'), $declarations[$overlap], []);
            }
        }

        return [
            ...LayerOverlapDiagnostic::forPrecedence($evidence),
            ...UnmatchedTypeDiagnostic::forEvidence($evidence, $context->projectScope, $context, $declarations[ArchitectureChannels::UNMATCHED_TYPE_DIAGNOSTIC_NAME]),
            ...UnmatchedExcludeDiagnostic::forInertClauses($evidence, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME, $context, $declarations[ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME]),
            ...DoubtedAssignmentDiagnostic::forDoubts(
                $evidence,
                $evidence->coverageState,
                $evidence->undecidedSymbolsByLayer(),
                $evidence->ownsIfExcludedSymbolsByLayer(),
                ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME,
            ),
        ];
    }
}
