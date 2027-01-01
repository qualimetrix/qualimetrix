<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootAudit;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * The verdict on the layer *declaration*: ways a view can fail
 * to describe the code it is supposed to describe.
 *
 * Its sibling {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule} judges the code — a forbidden edge is
 * debt a project can record and pay down. Nothing here is: a layer that can
 * never be reached, a pending layer that already matches, a layer shadowed by
 * a broader one declared earlier, an empty template, and a declaration with a
 * hole in its coverage are all statements that the configuration and the code
 * have drifted apart. Which is why the two are different types rather than one
 * class with a flag on some of its channels.
 *
 * Both read one
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence},
 * produced once per run by the shared {@see LayerEvidenceCollector}: `coverage` needs the coverage state,
 * `unreachable-layer` the merged assignment hits and the symbols each layer
 * could still own while the run could not decide them, `pending-layer-matched` the
 * merged match sets, `potential-shadow` the class-walk shadow evidence, and
 * `empty-template` only the configuration.
 */
final class LayerDeclarationValidator implements ConfigurationValidatorInterface
{
    public const string COVERAGE_DIAGNOSTIC_NAME = ArchitectureChannels::COVERAGE_DIAGNOSTIC_NAME;

    public const string UNREACHABLE_LAYER_DIAGNOSTIC_NAME = ArchitectureChannels::UNREACHABLE_LAYER_DIAGNOSTIC_NAME;

    public const string POTENTIAL_SHADOW_DIAGNOSTIC_NAME = ArchitectureChannels::POTENTIAL_SHADOW_DIAGNOSTIC_NAME;

    public const string EMPTY_TEMPLATE_DIAGNOSTIC_NAME = ArchitectureChannels::EMPTY_TEMPLATE_DIAGNOSTIC_NAME;

    public const string PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME = ArchitectureChannels::PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME;

    public function __construct(
        private readonly LayerEvidenceCollector $evidence,
    ) {}

    public static function producerRuleName(): string
    {
        return ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;
    }

    /**
     * Shared with {@see LayerDeclarationRule}, the rule this validator belongs
     * to: registry assembly refuses the two declaring different shapes under
     * one producer name.
     */
    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /**
     * Occurrences: none of the emission sites passes a `metricValue:`,
     * so there is no magnitude to declare a direction for. That every one of
     * them is a configuration error is not said here — it follows from this
     * class implementing {@see ConfigurationValidatorInterface}, and is
     * stamped where the registry is assembled.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        $descriptions = [
            self::COVERAGE_DIAGNOSTIC_NAME => 'Reports analysed classes and dependency edges that belong to no declared layer.',
            self::UNREACHABLE_LAYER_DIAGNOSTIC_NAME => 'Reports a declared layer whose criteria matched no class and no dependency-edge end.',
            self::POTENTIAL_SHADOW_DIAGNOSTIC_NAME => 'Reports a more specific layer declared after a broader one that takes its classes first.',
            self::EMPTY_TEMPLATE_DIAGNOSTIC_NAME => 'Reports a template layer without a concrete instance, or a named instance the run did not produce.',
            self::PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME => 'Reports a layer declared pending whose criteria now match code.',
            ArchitectureChannels::VIEW_REFINEMENT => 'Reports classes whose layer cannot be placed inside one layer of the refined view.',
            ArchitectureChannels::REQUIRED_ROOT => 'Reports missing required directories, omitted PHP files and declarations outside their allowed layers.',
        ];

        $declarations = [];
        foreach ($descriptions as $name => $description) {
            $declarations[$name] = ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs($description)
                ->selectedAs(ChannelSelectionRole::FilterExempt);
        }

        return $declarations;
    }

    /**
     * The emission order is the one the single `analyze()` produced before the
     * split, and it is load-bearing: reports that do not sort — SARIF among
     * them — publish findings in production order.
     *
     * **Two verdicts need the whole project.** `unreachable-layer` and
     * `empty-template` say that no class matches a declaration, which is a
     * fact about the pair (configuration, run scope): a run narrowed below the
     * project's autoload roots cannot tell a layer that matches nothing from
     * one whose classes are outside the slice, and both fail the run. They are
     * withheld there, on the predicate `architecture.unmatched-exclude` reads,
     * and the report's project scope names them as not judged. A project whose
     * manifest declares no readable production autoload is judged: its paths
     * are the project, and a typo in a layer there is an error as it was
     * before the gate existed. The other three draw only on what the run did read — a
     * gap, a pending layer's match, a shadow between two matches of one
     * analysed class — and stay true of any slice.
     *
     * @return list<Finding>
     */
    public function validate(AnalysisContext $context): array
    {
        $views = $this->evidence->collect($context);
        $findings = [];
        $roots = [];
        foreach ($views as $evidence) {
            array_push($findings, ...self::forView($evidence, $context));
            $parent = $evidence->architecture->refines();
            if ($parent !== null) {
                array_push($findings, ...ViewRefinementDiagnostic::between($evidence, $views[$parent]));
            }
            $view = $evidence->architecture;
            if ($view->declarations->requiredRoots->roots !== []) {
                $roots[$view->name()] = [$view->declarations->requiredRoots, $view->registry()];
            }
        }
        if ($roots !== []) {
            array_push($findings, ...RootAudit::validate($roots, $context, $this->evidence->requiredRoots($context)));
        }
        return $findings;
    }

    /** @return list<Finding> */
    private static function forView(LayerEvidence $evidence, AnalysisContext $context): array
    {
        $definitions = $evidence->architecture->registry()->definitions();
        $judgesAbsence = $context->projectScope->judgesNamespaceClaims();

        return [
            ...DeclaredLayerReachability::coverage($evidence, $evidence->architecture->coverage(), $evidence->coverageState),
            ...($judgesAbsence ? DeclaredLayerReachability::unreachableLayers($evidence) : []),
            ...DeclaredLayerReachability::pendingLayersMatched($evidence, $definitions, $evidence->matchedCounts()),
            ...PotentialShadowDiagnostic::forShadows($evidence->classes->shadowEvidence, $evidence->architecture->name(), $evidence->message('')),
            ...($judgesAbsence ? TemplateInstanceDiagnostic::emptyTemplates($evidence) : []),
            ...($judgesAbsence ? TemplateInstanceDiagnostic::missingInstances($evidence) : []),
        ];
    }
}
