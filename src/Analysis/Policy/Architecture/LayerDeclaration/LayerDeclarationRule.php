<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Reports observed gaps between declared layer criteria and their effects. */
final class LayerDeclarationRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;

    public const string DESCRIPTION = 'Reports declared layer criteria whose observed effects differ from the declaration.';
    public const string DOCS_PAGE = 'rules/architecture.md';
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
            ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Reports a layer\'s exclude clause that removed no class while the layer\'s own criteria matched some.')
                ->withGates(self::prepared(ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME, 'declared-exclude-clause'), new PopulationGate('namespace-scope', new FindingChannel(ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME), SymbolLevel::Project, 'declared-exclude-clause', new ContextGuard('namespaceClaimsJudged'), 'Namespace absence cannot be judged.'), ...UnmatchedExcludeDiagnostic::populationGates()),
            ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Counts the symbols whose layer assignment is in doubt because a layer criterion could not be answered about them.')
                ->withGates(self::prepared(ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME, 'project')),
            ArchitectureChannels::LAYER_OVERLAP_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Reports classes taken from a reachable non-pattern layer by an earlier layer.')
                ->withGates(self::prepared(ArchitectureChannels::LAYER_OVERLAP_DIAGNOSTIC_NAME, 'precedence-pair')),
            ArchitectureChannels::UNMATCHED_TYPE_DIAGNOSTIC_NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
                ->describedAs('Reports an authored layer type that the complete run did not meet.')->withGates(self::prepared(ArchitectureChannels::UNMATCHED_TYPE_DIAGNOSTIC_NAME, 'authored-type-occurrence'), ...UnmatchedTypeDiagnostic::populationGates()),
        ];
    }

    private static function prepared(string $channel, string $unit): PopulationGate
    {
        return new PopulationGate('prepared-evidence', new FindingChannel($channel), SymbolLevel::Project, $unit, new ContextGuard('preparedEvidenceAvailable'), 'Prepared layer evidence is unavailable.', 'invocation');
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        $views = $this->evidence->collect($context);
        $declarations = self::channelDeclarations();
        if ($views === []) {
            foreach ($declarations as $code => $declaration) {
                $context->admit(self::NAME, new FindingChannel($code), SymbolLevel::Project, PopulationIdentity::invocation(self::NAME), $declaration, [GateInput::context('preparedEvidenceAvailable', false)]);
            }
            return [];
        }
        $findings = [];
        foreach ($views as $evidence) {
            array_push($findings, ...self::forView($context, $evidence, $declarations));
        }
        return $findings;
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
        $context->admit(self::NAME, new FindingChannel($doubted), SymbolLevel::Project, PopulationIdentity::selector($view, 'project'), $declarations[$doubted], [GateInput::context('preparedEvidenceAvailable', true)]);
        foreach ($evidence->architecture->registry()->layerNames() as $later) {
            foreach ($evidence->lostByPrecedence($later) as $pair) {
                $context->admit(self::NAME, new FindingChannel($overlap), SymbolLevel::Project, PopulationIdentity::selector(json_encode([$view, $later, $pair['earlier']], \JSON_THROW_ON_ERROR), 'precedence-pair'), $declarations[$overlap], [GateInput::context('preparedEvidenceAvailable', true)]);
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
