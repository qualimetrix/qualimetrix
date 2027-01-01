<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\InvalidLayerDefinitionException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/**
 * Instantiates a concrete {@see LayerDefinition} from a
 * {@see TemplateLayerDefinition} and a single observed binding tuple.
 *
 * Keeping this operation separate from {@see LayerExpansionStage} gives the
 * substitution rules, validation, and error messages one owner.
 *
 * Ordinary expansion reports a {@see ConfigurationRefusal}; a private
 * assignment binding declines with {@see AssignmentLimit} when:
 * - The tuple is incomplete (a variable referenced by the template is not
 *   bound). This typically happens under {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode::Any}
 *   with multiple capture-producing patterns binding different variables.
 * - The substituted name violates the layer-name grammar (binding values
 *   must consist of letters, digits, hyphens, and underscores, starting
 *   with a letter).
 *
 * @qmx-threshold coupling.instability 0.818182 -- Live and restored layers both need the same expansion rules; this adapter has two entry points.
 */
final class LayerInstantiator
{
    /**
     * @param array<string, string> $bindings
     * @param string|null $path Null for a private binding that discards diagnostics.
     *
     * @throws ConfigurationRefusal|AssignmentLimit
     */
    public function instantiate(TemplateLayerDefinition $template, array $bindings, ?string $path = 'architecture.layers'): LayerDefinition
    {
        // Pre-flight: every variable referenced by the template (in name OR
        // in any capture-producing pattern) must be bound. Under
        // {@see MatchMode::Any} with patterns that each bind a different
        // variable, the first matching pattern can return a partial tuple —
        // we surface that as an explicit, actionable error rather than
        // letting it surface as "invalid name format" (the substituted
        // name retains literal `{var}` placeholders).
        $missing = array_values(array_diff($template->variables(), array_keys($bindings)));
        if ($missing !== []) {
            if ($path === null) {
                throw new AssignmentLimit(expansionOnly: true);
            }
            throw ConfigurationRefusal::atResolvedKey(
                RefusedPosition::open(explode('.', $path), $template->nameTemplate()),
                \sprintf(
                    'LayerExpansionStage: template "%s" produced an incomplete binding tuple %s — variable(s) "%s" '
                    . 'were not bound by any matching capture-producing pattern. '
                    . 'This typically happens when "match: any" is combined with multiple capture-producing patterns '
                    . 'that each bind a different variable. Switch to "match: all" so every pattern is required and '
                    . 'their bindings union, or ensure each capture-producing pattern binds every variable referenced '
                    . 'in the name template.',
                    $template->nameTemplate(),
                    self::renderBindings($bindings),
                    implode('", "', $missing),
                ),
            );
        }

        $concreteName = CapturePattern::applySubstitution($template->nameTemplate(), $bindings);
        $concreteMembership = self::substituteMembership($template->membership(), $bindings);

        try {
            return LayerDefinition::expanded(
                $concreteName,
                $concreteMembership,
                $template->nameTemplate(),
                exposedPatterns: $template->exposedPatterns === null ? null : array_map(
                    static fn(string $pattern): string => CapturePattern::applySubstitution($pattern, $bindings),
                    $template->exposedPatterns,
                ),
                encapsulation: $template->encapsulation,
            );
        } catch (InvalidLayerDefinitionException $e) {
            if ($path === null) {
                throw new AssignmentLimit(expansionOnly: true);
            }
            throw ConfigurationRefusal::atResolvedKey(
                RefusedPosition::open(explode('.', $path), $template->nameTemplate()),
                \sprintf(
                    'LayerExpansionStage: template "%s" produced invalid concrete layer name "%s" for bindings %s — %s. '
                    . 'Binding values must consist of letters, digits, hyphens, and underscores, starting with a letter.',
                    $template->nameTemplate(),
                    $concreteName,
                    self::renderBindings($bindings),
                    $e->getMessage(),
                ),
                previous: $e,
            );
        }
    }

    /**
     * @param array<string, string> $bindings
     */
    private static function substituteMembership(MembershipSpec $membership, array $bindings): MembershipSpec
    {
        $patterns = array_map(
            static fn(string $pattern): string => CapturePattern::applySubstitution($pattern, $bindings),
            $membership->patterns,
        );

        $exclude = $membership->exclude !== null
            ? new ExcludeSpec(
                patterns: array_map(
                    static fn(string $pattern): string => CapturePattern::applySubstitution($pattern, $bindings),
                    $membership->exclude->patterns,
                ),
                suffix: $membership->exclude->suffix,
                attributes: $membership->exclude->attributes,
                implements: $membership->exclude->implements,
                extends: $membership->exclude->extends,
                mode: $membership->exclude->mode,
                memberAttributes: $membership->exclude->memberAttributes,
                namedTypes: $membership->exclude->namedTypes,
            )
            : null;

        // Non-pattern criteria do not currently support captures; they pass
        // through verbatim. If/when captures are added to suffix or FQN
        // criteria, swap this for the same applySubstitution call.
        return new MembershipSpec(
            patterns: $patterns,
            suffix: $membership->suffix,
            attributes: $membership->attributes,
            implements: $membership->implements,
            extends: $membership->extends,
            mode: $membership->mode,
            exclude: $exclude,
            memberAttributes: $membership->memberAttributes,
            namedTypes: $membership->namedTypes,
        );
    }

    /**
     * @param array<string, string> $bindings
     */
    private static function renderBindings(array $bindings): string
    {
        $parts = [];
        foreach ($bindings as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        return '{' . implode(', ', $parts) . '}';
    }
}
