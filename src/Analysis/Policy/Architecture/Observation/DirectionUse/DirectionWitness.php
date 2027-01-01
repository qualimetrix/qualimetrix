<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;

/**
 * Keep the first site and the cheapest fallback. Both reuse strings from
 * the population index; comparisons never rebuild an escaped identity.
 *
 * @phpstan-import-type Site from DirectionSite
 */
final class DirectionWitness
{
    private ?DirectionSite $first = null;
    private ?DirectionSite $fallback = null;
    public private(set) bool $used = false;
    public ?string $uncertainty = null;
    public bool $stale = false;
    public bool $partialRanking = false;

    public function __construct(public readonly DirectionUse $selection) {}

    /** @param array<string,true>|null $targets */
    public function allows(string $kind, ?array $targets): bool
    {
        if ($targets !== null && !isset($targets[$this->selection->to])) {
            return false;
        }
        $relations = $this->selection->relations;
        return $relations === null || \in_array($kind, $relations, true);
    }

    public function observe(Dependency $edge, DirectionPopulation $population, string $from, string $to, ?string $target): void
    {
        $population->work->record([$edge->source->file->value(), $edge->location->file()?->value()]);
        $source = $edge->source;
        $declaration = $population->declaration($source->file->value(), $source->logical, $source->ordinal->value);
        if ($declaration === null || $target === null) {
            $this->uncertainty ??= 'The dependency lacks a verified internal declaration at one or both ends.';
            return;
        }
        $this->used = true;
        $line = $edge->location->line();
        $file = $edge->location->file()?->value();
        if ($line === null || $file === null || $line < 1) {
            $this->partialRanking = true;
            return;
        }
        $this->rank(new DirectionSite($from, $to, [
            'declaration' => $population->key($declaration), 'target' => $target, 'file' => $file,
            'line' => $line, 'kind' => $edge->type->value,
        ]));
    }

    private function rank(DirectionSite $site): void
    {
        if ($this->first === null || $site->precedes($this->first)) {
            $this->first = $site;
        }
        $fallback = $this->fallback;
        if ($fallback === null || $site->cost < $fallback->cost || ($site->cost === $fallback->cost && $site->precedes($fallback))) {
            $this->fallback = $site;
        }
    }

    /**
     * Maximize the number of representable answers first. Spend any surplus
     * on preferred examples in declaration order. Idle grants cost nothing.
     *
     * @param list<self> $answers
     */
    public static function allocate(array $answers, int $available): void
    {
        $ordered = $answers;
        usort($ordered, static fn(self $a, self $b): int => ($a->fallback->cost ?? \PHP_INT_MAX) <=> ($b->fallback->cost ?? \PHP_INT_MAX));
        foreach ($ordered as $answer) {
            if ($answer->fallback === null) {
                break;
            }
            if ($answer->fallback->cost > $available) {
                $answer->partialRanking = true;
                $answer->first = $answer->fallback = null;
                continue;
            }
            $available -= $answer->fallback->cost;
        }
        foreach ($answers as $answer) {
            if ($answer->first === null) {
                continue;
            }
            \assert($answer->fallback !== null);
            $extra = $answer->first->cost - $answer->fallback->cost;
            if ($extra > $available) {
                $answer->first = $answer->fallback;
                $answer->partialRanking = true;
            } else {
                $available -= $extra;
            }
            $answer->fallback = null;
        }
    }

    /** @return Site|null */
    public function site(): ?array
    {
        return $this->first?->details;
    }
}
