<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use InvalidArgumentException;

/**
 * A layer entry parameterised by capture variables. Expanded into one or more
 * concrete {@see LayerDefinition} instances by
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage} based on the
 * observed binding tuples in the project's class set.
 *
 * **Construction-time invariant.** Every variable referenced in
 * {@see nameTemplate} must also appear in at least one capture-producing
 * pattern (a pattern in {@see MembershipSpec::$patterns} that itself
 * contains a `{var}` placeholder). A variable that appears only in the name
 * has no source of binding values — expansion would be non-deterministic.
 *
 * **How the criteria combine.** Exactly as they do for a static layer:
 * {@see MembershipSpec::$mode} governs cross-kind combination, and
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\CriteriaEvaluation::outcome()}
 * is the one place that applies it — for template observation and for runtime
 * membership alike. An earlier docblock here claimed an invariant in the
 * opposite direction, that non-capturing criteria always AND regardless of
 * mode, and attributed it to ADR 0059; the ADR says nothing about criterion
 * combination, the implementation has been mode-aware since 0.18, and the
 * website documents the mode-aware behaviour as the change it was.
 *
 * What IS specific to a template: only {@see MembershipSpec::$patterns} carries
 * capture variables, so only patterns can be bound to a produced instance. A
 * non-pattern criterion under {@code match: any} would therefore be OR-ed into
 * every instance as one project-wide net, and
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Configuration\LayersValidator}
 * refuses that combination rather than picking a reading for the author. Under
 * {@code match: all} the criterion narrows each instance inside the scope the
 * substituted pattern already fixes, which is bound, and is accepted.
 *
 * A residue worth knowing before the next change here: a NON-capture pattern
 * listed beside a capture-producing one acts as an AND-filter during
 * observation ({@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor}
 * skips a class that fails it) while at runtime both live in the single
 * {@code patterns} kind, whose entries are OR-ed. Observation is therefore
 * narrower than matching in that one shape.
 *
 * **Captures are allowed only in patterns and the name template.** Suffix,
 * attribute, implements, and extends entries are fixed strings — adding
 * captures to them would require a new
 * grammar for short-name suffixes, which is not motivated by any documented
 * test case.
 *
 * Variables are sorted in alphabetic order at construction so the
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage} can produce
 * stable tuple ordering regardless of declaration order in the YAML.
 *
 * @qmx-threshold health.cohesion 30.0 -- Independent immutable observations or stateless declaration operations intentionally have no shared instance-field graph; this finite class boundary keeps a further cohesion loss visible.
 */
final readonly class TemplateLayerDefinition
{
    /**
     * @var list<string> Sorted, distinct list of every capture variable
     *                   referenced by either {@see nameTemplate} or some
     *                   pattern in {@see membership}.
     */
    public array $variables;

    /**
     * @param list<string>|null $exposedPatterns References existing bindings only.
     *
     * @throws InvalidArgumentException If the name template is empty, the
     *                                  membership references no capture
     *                                  variables (templates must be
     *                                  parameterised), a variable appears
     *                                  in the name but in no
     *                                  capture-producing pattern, or the
     *                                  exclude or exposes clause references a variable
     *                                  not declared by the template's
     *                                  name/pattern variables.
     */
    public function __construct(
        public string $nameTemplate,
        public MembershipSpec $membership,
        public ?array $exposedPatterns = null,
    ) {
        if ($nameTemplate === '') {
            throw new InvalidArgumentException(
                'TemplateLayerDefinition: name template must not be empty.',
            );
        }

        $nameVariables = self::collectVariablesFromString($nameTemplate, 'name template');
        if ($nameVariables === []) {
            throw new InvalidArgumentException(\sprintf(
                'TemplateLayerDefinition: name template "%s" references no capture variables — declare a plain LayerDefinition instead.',
                $nameTemplate,
            ));
        }

        $patternVariables = self::collectPatternVariables($membership->patterns, 'pattern');
        $multiSegmentPatternVariables = self::collectMultiSegmentPatternVariables($membership->patterns);

        $missingFromPatterns = array_values(array_diff($nameVariables, $patternVariables));
        if ($missingFromPatterns !== []) {
            throw new InvalidArgumentException(\sprintf(
                'TemplateLayerDefinition: variable(s) "%s" referenced in name template "%s" but not bound by any capture-producing pattern. Add a pattern containing "{%s}" or remove the variable from the name template.',
                implode('", "', $missingFromPatterns),
                $nameTemplate,
                $missingFromPatterns[0],
            ));
        }

        $multiSegmentNameVariables = array_values(array_intersect($nameVariables, $multiSegmentPatternVariables));
        if ($multiSegmentNameVariables !== []) {
            throw new InvalidArgumentException(\sprintf(
                'TemplateLayerDefinition: variable(s) "%s" use :** in a membership pattern but also appear in layer name "%s". Concrete layer names cannot contain namespace separators; use :* for name-bound variables.',
                implode('", "', $multiSegmentNameVariables),
                $nameTemplate,
            ));
        }

        $allVariables = array_values(array_unique(array_merge($nameVariables, $patternVariables)));
        sort($allVariables);

        $this->variables = $allVariables;

        if ($membership->exclude !== null) {
            $this->validateReferences('exclude', $membership->exclude->patterns);
        }
        if ($exposedPatterns !== null) {
            CriterionListValidator::validate(self::class, 'exposes', $exposedPatterns);
            $this->validateReferences('exposes', $exposedPatterns);
        }
    }

    public function nameTemplate(): string
    {
        return $this->nameTemplate;
    }

    public function membership(): MembershipSpec
    {
        return $this->membership;
    }

    /**
     * @return list<string>
     */
    public function variables(): array
    {
        return $this->variables;
    }

    /**
     * Cheap structural check: returns true if {@code $rawString} contains
     * either a {@code &#123;} or a {@code &#125;} brace. Used by config-layer
     * validators to decide whether to take the template-construction path.
     *
     * Does NOT compile the pattern — that is left to the
     * {@see TemplateLayerDefinition} constructor (for name templates) and
     * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage} (for
     * runtime pattern matching). Strings containing unbalanced or malformed
     * braces still return true here, so the call site surfaces a
     * config-load error (via the constructor) instead of a silent classify
     * fallback to a static-layer code path.
     */
    public static function containsCaptureVariable(string $rawString): bool
    {
        return str_contains($rawString, '{') || str_contains($rawString, '}');
    }

    /**
     * @return list<string>
     */
    private static function collectVariablesFromString(string $rawString, string $contextLabel): array
    {
        try {
            return CapturePattern::extractVariables($rawString);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException(\sprintf(
                'TemplateLayerDefinition: %s "%s" has invalid capture grammar — %s',
                $contextLabel,
                $rawString,
                $e->getMessage(),
            ), 0, $e);
        }
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private static function collectPatternVariables(array $patterns, string $label): array
    {
        $collected = [];
        foreach ($patterns as $pattern) {
            $vars = self::collectVariablesFromString($pattern, $label);
            foreach ($vars as $var) {
                $collected[$var] = true;
            }
        }

        return array_keys($collected);
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private static function collectMultiSegmentPatternVariables(array $patterns): array
    {
        $collected = [];
        foreach ($patterns as $pattern) {
            foreach (CapturePattern::extractMultiSegmentVariables($pattern) as $variable) {
                $collected[$variable] = true;
            }
        }

        return array_keys($collected);
    }

    /**
     * Only positive membership patterns supply bindings for these clauses.
     *
     * @param list<string> $patterns
     */
    private function validateReferences(string $clause, array $patterns): void
    {
        $references = self::collectPatternVariables($patterns, $clause . ' pattern');
        $unknown = array_diff($references, $this->variables);
        if ($unknown === []) {
            return;
        }

        throw new InvalidArgumentException(\sprintf(
            'TemplateLayerDefinition: %s clause references undeclared variable(s) "%s" not bound by the template "%s" (declared variables: "%s"). %s can only refer to variables already declared in the name template or capture-producing patterns.',
            $clause,
            implode('", "', $unknown),
            $this->nameTemplate,
            implode('", "', $this->variables),
            ucfirst($clause),
        ));
    }
}
