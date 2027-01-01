<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Possible first owners without a complete expansion of the authored entries. */
final readonly class UncertainPlacement
{
    /** @param list<LayerDefinition|TemplateLayerDefinition> $entries */
    private function __construct(private array $entries, private int $limit, private ?ClassSet $witnesses, private ?MembershipWork $shared) {}

    /**
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries Unexpanded, in authored order.
     *
     * @return array{Closure(SymbolPath):(list<string|null>|string), int}
     */
    public static function forEntries(array $entries, int $limit = 4096, ?ClassSet $witnesses = null, ?MembershipWork $shared = null): array
    {
        return [(new self($entries, $limit, $witnesses, $shared))->owners(...), \count($entries)];
    }

    /** @return list<string|null>|string Possible owners or a local refusal. */
    private function owners(SymbolPath $declared): array|string
    {
        // Failure of the shared context budget must escape the local scan.
        $context = $this->witnesses?->contextFor($declared);
        if ($context !== null && !$context->graphBacked) {
            return 'No verified class context for placement.';
        }
        $scan = null;
        try {
            $length = \strlen((string) $declared->namespace) + \strlen((string) $declared->type) + 1;
            $scan = MembershipWork::forDeclaration($this->limit, $length);
            $name = $declared->toString();
            $owners = [];
            if ($context !== null) {
                $this->walk($length, static fn(MembershipSpec $spec): CriterionOutcome => LayerCriteriaMatcher::reachMembership($context, $spec), $scan, $owners);
            } else {
                foreach (DeclaredSpellings::candidates($name) as $candidate) {
                    $this->walk($length, self::byName($name, $candidate), $scan, $owners);
                }
            }

            return array_values($owners);
        } catch (AssignmentLimit $limit) {
            return "Local placement scan (up to {$this->limit} units): " . $limit->getMessage();
        } catch (PatternEvaluationFailed) {
            return 'Local placement pattern evaluation failed.';
        } finally {
            $this->shared?->includeDeclaration($scan, $this->limit);
        }
    }

    /** @return Closure(MembershipSpec):CriterionOutcome */
    private static function byName(string $name, ?string $exact): Closure
    {
        $context = LayerCriteriaMatcher::nameOnlyContext($exact ?? $name);
        return static fn(MembershipSpec $spec): CriterionOutcome => $exact === null && self::mayVary($context->fqn, $context->shortName, $spec)
            ? CriterionOutcome::Undecidable
            : LayerCriteriaMatcher::reachMembership($context, $spec);
    }

    /**
     * @param Closure(MembershipSpec):CriterionOutcome $match
     * @param array<string, string|null> $owners
     */
    private function walk(int $length, Closure $match, MembershipWork $scan, array &$owners): void
    {
        foreach ($this->entries as $entry) {
            $scan->placementStep($length, \count($owners));
            if (isset($entry->nameTemplate)) {
                // An unseen witness can restore an absent instance. Templates cannot be granted.
                $owners[$entry->nameTemplate] = $entry->nameTemplate;
                continue;
            }
            $spec = $entry->membership;
            $scan->scan($spec, 2);
            $outcome = $match($spec);
            if ($outcome !== CriterionOutcome::DoesNotMatch) {
                $owner = $entry->name ?? throw new LogicException('Expected a named static layer.');
                $owners[$owner] = $owner;
            }
            if ($outcome === CriterionOutcome::Matches) {
                return;
            }
        }
        $owners[''] = null;
    }

    /** Folding can disprove a match but cannot establish it for a case-sensitive literal. */
    private static function mayVary(string $name, string $short, MembershipSpec $spec): bool
    {
        $fold = strtolower($name);
        $suffix = strtolower($short);
        foreach ([$spec, $spec->exclude] as $side) {
            if ($side === null) {
                continue;
            }
            if (array_any($side->patterns, static fn(string $pattern): bool => strtoupper($pattern) !== strtolower($pattern)
                && CapturePattern::matches(strtolower($pattern), $fold))) {
                return true;
            }
            if (array_any($side->suffix, static fn(string $ending): bool => strtoupper($ending) !== strtolower($ending)
                && str_ends_with($suffix, strtolower($ending)))) {
                return true;
            }
        }

        return false;
    }
}
