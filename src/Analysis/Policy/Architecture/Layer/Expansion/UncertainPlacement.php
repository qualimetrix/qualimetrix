<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Possible first owners when an unverified input could change any graph fact. */
final readonly class UncertainPlacement
{
    /** @param list<LayerDefinition|TemplateLayerDefinition> $entries */
    private function __construct(private array $entries, private int $limit) {}

    /**
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries Unexpanded, in authored order.
     *
     * @return array{Closure(SymbolPath):list<string|null>, int}
     */
    public static function forEntries(array $entries, int $limit = 4096): array
    {
        return [(new self($entries, $limit))->owners(...), \count($entries)];
    }

    /** @return list<string|null> Empty when this declaration alone exhausted its allowance. */
    private function owners(SymbolPath $declared): array
    {
        try {
            $length = \strlen($declared->namespace ?? '') + \strlen($declared->type ?? '') + 1;
            $scan = MembershipWork::forDeclaration($this->limit, $length);
            $name = $declared->toString();
            $owners = [];
            foreach (DeclaredSpellings::candidates($name) as $candidate) {
                $this->walk($name, $candidate, $scan, $owners);
            }

            return array_values($owners);
        } catch (AssignmentLimit|PatternEvaluationFailed) {
            return [];
        }
    }

    /** @param array<string, string|null> $owners */
    private function walk(string $name, ?string $exact, MembershipWork $scan, array &$owners): void
    {
        $context = LayerCriteriaMatcher::nameOnlyContext($exact ?? $name);
        foreach ($this->entries as $entry) {
            $scan->placementStep(\strlen($name), \count($owners));
            if (isset($entry->nameTemplate)) {
                // An unseen witness can restore an absent instance. Templates cannot be granted.
                $owners[$entry->nameTemplate] = $entry->nameTemplate;
                continue;
            }
            $spec = $entry->membership;
            $scan->scan($spec, 2);
            $outcome = $exact === null && self::mayVary($context->fqn, $context->shortName, $spec)
                ? CriterionOutcome::Undecidable
                : LayerCriteriaMatcher::reachMembership($context, $spec);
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
