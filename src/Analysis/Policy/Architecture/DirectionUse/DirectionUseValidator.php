<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\DirectionUse;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Core\Symbol\SymbolLevel;

final class DirectionUseValidator implements ConfigurationValidatorInterface
{
    public function __construct(private readonly LayerEvidenceCollector $evidence) {}

    public static function producerRuleName(): string
    {
        return DirectionUseRule::NAME;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [DirectionUseRule::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)
            ->selectedAs(ChannelSelectionRole::FilterExempt)];
    }

    /** @return list<Finding> */
    public function validate(AnalysisContext $context): array
    {
        $walk = $this->evidence->directions($context);
        if ($walk === null) {
            return [];
        }
        $omissions = $this->evidence->requiredRoots($context)->directionScope->omissions ?? [];
        $findings = [];
        foreach ($walk->questions as $view => $questions) {
            foreach ($questions as $question) {
                $key = DirectionObligations::key($view, $question->selection);
                if (!$context->expectsPolicy(DirectionUseRule::NAME, $key)) {
                    $key = 'local:' . $key;
                }
                if ($context->expectsPolicy(DirectionUseRule::NAME, $key)) {
                    $answer = new DirectionAnswer($view, $question);
                    array_push($findings, ...$answer->publish($context, $key, $omissions));
                }
            }
        }

        return $findings;
    }
}
