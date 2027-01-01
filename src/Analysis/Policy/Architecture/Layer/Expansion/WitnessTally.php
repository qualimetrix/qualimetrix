<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;

/**
 * Counts what one template's witnesses establish about its bindings.
 *
 * A class with an established match in a layer declared earlier belongs to that
 * layer, so it witnesses no binding. An earlier layer the run could not answer
 * about takes nothing: its doubt is published, and the binding stays.
 *
 * @phpstan-type AbsorbedTuple array{bindings: array<string, string>, takenBy: array<string, non-empty-list<string>>}
 * @phpstan-type Observation array{tuples: list<array<string, string>>, hasProvisionalTuples: bool, provisional: array<int,true>, exclude: CriterionOutcome, excluded: list<array<string, string>>, absorbed: list<AbsorbedTuple>, uncertainPrecedence?:true, conditional?:array<string,string>}
 * @phpstan-type Precedence array{optional:array<string,true>, conditional:array<string,string>}
 */
final class WitnessTally
{
    /** @var array<string, array<string, string>> */
    private array $observed = [];

    /** @var array<string, true> */
    private array $certain = [];

    /** @var array<string, array<string, string>> */
    private array $absorbed = [];

    /** @var array<string, array<string, non-empty-list<string>>> Tuple key => earlier layer => FQNs. */
    private array $takers = [];

    /** @var array<string, array<string, string>> */
    private array $excluded = [];

    private CriterionOutcome $exclude = CriterionOutcome::DoesNotMatch;
    /** @var array{uncertainPrecedence?:true, conditional?:array<string,string>} */
    private array $placement = [];

    /**
     * @param list<LayerDefinition> $earlier Concrete layers of the declarations before the template.
     * @param Precedence|null $precedence Earlier optional instances and their own witnesses, only during placement replay.
     */
    public function __construct(private readonly array $earlier, private readonly ?ExpansionWork $work = null, private readonly ?array $precedence = null) {}

    /**
     * Whether the template's `exclude:` removed the class. One removal outweighs any unanswered class.
     *
     * @param array<string, string> $tuple
     */
    public function excludes(array $tuple, CriterionOutcome $outcome): bool
    {
        if ($outcome === CriterionOutcome::Matches || $this->exclude === CriterionOutcome::DoesNotMatch) {
            $this->exclude = $outcome;
        }

        if ($outcome !== CriterionOutcome::Matches) {
            return false;
        }
        $key = self::tupleKey($tuple);
        $this->work?->witnessGrowth(\count($this->excluded));
        $this->excluded[$key] = $tuple;

        return true;
    }

    /** @param array<string, string> $tuple */
    public function absorption(array $tuple, ClassContext $context): CriterionOutcome
    {
        $this->work?->checkpoint()?->__invoke(1024 * \count($this->earlier) + 144 * (\count($context->ancestryCuts['parentChain']) + \count($context->ancestryCuts['interfaces'])));
        if ($this->precedence !== null) {
            return $this->placementAbsorption($context);
        }
        $answers = LayerRegistry::evaluate($this->earlier, $context);
        $owner = $answers['established'][0] ?? null;
        if ($owner === null) {
            if ($answers['undecided'] !== []) {
                $this->placement['uncertainPrecedence'] = true;
            }
            return CriterionOutcome::DoesNotMatch;
        }
        $this->recordAbsorption($tuple, $context->fqn, $owner->layerName);
        return CriterionOutcome::Matches;
    }

    /** A later certain match still takes the witness if every optional owner disappears. */
    private function placementAbsorption(ClassContext $context): CriterionOutcome
    {
        if (isset($this->precedence['conditional'][$context->fqn])) {
            return CriterionOutcome::Matches;
        }
        $outcome = CriterionOutcome::DoesNotMatch;
        foreach ($this->earlier as $layer) {
            $membership = LayerCriteriaMatcher::reachMembership($context, $layer->membership);
            if ($membership === CriterionOutcome::Matches && !isset($this->precedence['optional'][$layer->name()])) {
                return CriterionOutcome::Matches;
            }
            if ($membership !== CriterionOutcome::DoesNotMatch) {
                $outcome = CriterionOutcome::Undecidable;
            }
        }
        return $outcome;
    }

    /** @param array<string,string> $tuple */
    private function recordAbsorption(array $tuple, string $fqn, string $layer): void
    {
        $key = self::tupleKey($tuple);
        $this->work?->witnessGrowth(\count($this->absorbed));
        $this->absorbed[$key] = $tuple;
        $this->work?->witnessGrowth(
            \count($this->takers),
            \count($this->takers[$key] ?? []),
            \count($this->takers[$key][$layer] ?? []),
        );
        $this->takers[$key][$layer][] = $fqn;
    }

    /**
     * @param array<string, string> $tuple
     * @param Closure(int): void $reserveOne Receives the one-based position of a new binding before it is stored.
     */
    public function witness(array $tuple, CriterionOutcome $membership, Closure $reserveOne, CriterionOutcome $absorption, string $template, string $fqn): void
    {
        $key = self::tupleKey($tuple);
        if (!isset($this->observed[$key])) {
            $reserveOne(\count($this->observed) + 1);
            $this->work?->witnessGrowth(\count($this->observed));
            $this->observed[$key] = $tuple;
        }
        // Any certain witness establishes this binding within this template.
        if ($membership !== CriterionOutcome::Matches) {
            return;
        }
        if ($absorption === CriterionOutcome::Undecidable) {
            // Either an earlier layer owns this class or it creates this instance.
            // Other classes cannot rely on the same instance existing.
            $this->work?->conditional($template, $fqn, \count($this->placement['conditional'] ?? []));
            $this->placement['conditional'][$fqn] = CapturePattern::applySubstitution($template, $tuple);
            return;
        }
        $this->work?->witnessGrowth(\count($this->certain));
        $this->certain[$key] = true;
    }

    /**
     * Neither the class order nor the worker that read a class may show here.
     *
     * @param list<string> $variables
     *
     * @return Observation
     */
    public function observation(array $variables): array
    {
        // Sorting separates the map; the provisional index keeps its original keys.
        $this->work?->checkpoint()?->__invoke(272 * \count($this->observed));
        $tuples = self::sortTuplesLexicographically($this->observed, $variables);
        $provisional = array_map(static fn(): true => true, array_filter(
            array_keys($tuples),
            fn(string|int $key): bool => !isset($this->certain[$key]),
        ));
        $absorbed = [];
        $this->work?->checkpoint()?->__invoke(160 * \count($this->absorbed));
        foreach (self::sortTuplesLexicographically(array_diff_key($this->absorbed, $this->observed), $variables) as $key => $tuple) {
            $owners = $this->takenBy($key);
            $this->work?->witnessGrowth(0, list: \count($absorbed));
            $absorbed[] = ['bindings' => $tuple, 'takenBy' => $owners];
        }

        $this->work?->checkpoint()?->__invoke(32 * \count($tuples) + 112 * \count($this->excluded));

        return [
            'tuples' => array_values($tuples),
            'hasProvisionalTuples' => $provisional !== [],
            'provisional' => $provisional,
            'exclude' => $this->exclude,
            'excluded' => array_values(self::sortTuplesLexicographically($this->excluded, $variables)),
            'absorbed' => $absorbed,
            ...$this->placement,
        ];
    }

    /** @return array<string, non-empty-list<string>> In declaration order. */
    private function takenBy(string $key): array
    {
        $takenBy = [];
        foreach ($this->earlier as $layer) {
            $classes = $this->takers[$key][$layer->name()] ?? [];
            if ($classes !== []) {
                $this->work?->witnessGrowth(\count($takenBy), extra: 32 * \count($classes));
                sort($classes, \SORT_STRING);
                $takenBy[$layer->name()] = $classes;
            }
        }

        return $takenBy;
    }

    /**
     * Builds a deterministic string key for tuple deduplication. The
     * delimiter pair ({@code 0x1F} between entries, {@code 0x00} between
     * name and value) is unlikely to appear in any sane binding value
     * (PHP FQN segments) but is fine even if it does — the only requirement
     * is that {@code (variable name, value)} pairs in canonical order
     * are uniquely encoded.
     *
     * Accepts a mutable copy on purpose: {@code ksort} mutates in place and
     * we want the local copy sorted without affecting the caller's tuple,
     * which is also stored in {@code $observed} for later dedup hits.
     *
     * @param array<string, string> $tuple
     */
    private static function tupleKey(array $tuple): string
    {
        ksort($tuple);

        $parts = [];
        foreach ($tuple as $name => $value) {
            $parts[] = $name . "\x00" . $value;
        }

        return implode("\x1F", $parts);
    }

    /**
     * Sorts the tuple list lexicographically by the template's variable
     * order. {@see TemplateLayerDefinition::$variables} is already sorted
     * alphabetically at construction, so callers see a deterministic
     * order regardless of declaration form.
     *
     * @param array<string,array<string, string>> $tuples
     * @param list<string> $variableOrder
     *
     * @return array<string,array<string, string>>
     */
    private static function sortTuplesLexicographically(array $tuples, array $variableOrder): array
    {
        uasort($tuples, static function (array $a, array $b) use ($variableOrder): int {
            foreach ($variableOrder as $variable) {
                $cmp = strcmp($a[$variable] ?? '', $b[$variable] ?? '');
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return 0;
        });

        return $tuples;
    }
}
