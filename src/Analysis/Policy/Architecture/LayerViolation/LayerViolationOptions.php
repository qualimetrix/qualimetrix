<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerViolation;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionWordSet;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeOptions;

/**
 * Options for forbidden-edge findings only. Declaration diagnostics and
 * unassigned-class findings each have independent producer options.
 *
 * Removed declaration severity keys retain refusal wording so an authored
 * setting cannot silently become inert. Coverage severity still belongs to
 * the architecture section's `coverage: ignore|warn|error` setting.
 */
final readonly class LayerViolationOptions implements RuleOptionsInterface
{
    use LayerEdgeOptions;
    /**
     * Duplicates {@see LayerViolationRule::NAME} as a literal rather than
     * referencing the class constant, so this Options DTO does not gain a
     * dependency edge onto the rule it configures (options → rule would
     * invert the natural rule → options relationship the rest of the
     * codebase follows).
     */
    private const string RULE_NAME = 'architecture.layer-violation';

    /**
     * The three removed severity keys are retired with owner-declared wording,
     * not accepted as live options. The schema refuses them before construction
     * and names both the removal and its replacement. Treating them as
     * unknown keys would lose that migration advice; accepting them would
     * silently discard a setting for diagnostics that always fail the run.
     * The retired declaration keeps the removed configuration traceable.
     */
    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'severity' => RuleOptionShape::words(RuleOptionWordSet::foldingCase('info', 'warning', 'error'))->orNull(),
        ])->retiring('empty-template-severity', self::retiredSeverity('empty_template_severity'))
            ->retiring('potential-shadow-severity', self::retiredSeverity('potential_shadow_severity'))
            ->retiring('unreachable-layer-severity', self::retiredSeverity('unreachable_layer_severity'));

    }

    private static function retiredSeverity(string $key): string
    {
        return \sprintf(
            'Option "%s" for rule "%s" no longer exists. The channel it configured reports a configuration'
            . ' error, which always fails the run regardless of "fail_on" and can never be accepted by a'
            . ' baseline, so its severity was not a behaviour setting. Remove the key; to decline the'
            . ' coverage diagnostic itself, set "coverage: ignore" in the architecture section.',
            $key,
            self::RULE_NAME,
        );
    }
}
