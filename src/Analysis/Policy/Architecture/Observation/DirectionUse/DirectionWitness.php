<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;

/** Keep two references into the graph: the first site in report order and the cheapest fallback. */
final class DirectionWitness
{
    private ?Dependency $first = null;
    private ?Dependency $fallback = null;
    private int $minimum = \PHP_INT_MAX;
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

    public function observe(Dependency $edge, DirectionPopulation $population): void
    {
        $population->work->record([$edge->source->file->value(), $edge->location->file()?->value()]);
        if (!$population->verified($edge->source->toCanonical(), $edge->targetLogical())) {
            $this->uncertainty ??= 'The dependency lacks a verified internal declaration at one or both ends.';
            return;
        }
        $this->used = true;
        $this->rank($edge);
    }

    private function rank(Dependency $edge): void
    {
        $line = $edge->location->line();
        $file = $edge->location->file()?->value();
        if ($line === null || $file === null || $line < 1) {
            $this->partialRanking = true;
            return;
        }
        if ($this->first === null || self::compare($edge, $this->first) < 0) {
            $this->first = $edge;
        }
        $this->keepFallback($edge, self::cost($edge));
    }

    private function keepFallback(Dependency $edge, int $cost): void
    {
        if ($cost < $this->minimum || ($cost === $this->minimum && $this->fallback !== null && self::compare($edge, $this->fallback) < 0)) {
            $this->minimum = $cost;
            $this->fallback = $edge;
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
        usort($ordered, static fn(self $a, self $b): int => $a->minimum <=> $b->minimum);
        foreach ($ordered as $answer) {
            if ($answer->fallback === null) {
                break;
            }
            if ($answer->minimum > $available) {
                $answer->partialRanking = true;
                $answer->first = $answer->fallback = null;
                continue;
            }
            $available -= $answer->minimum;
        }
        foreach ($answers as $answer) {
            if ($answer->first === null) {
                continue;
            }
            $extra = self::cost($answer->first) - $answer->minimum;
            if ($extra > $available) {
                $answer->first = $answer->fallback;
                $answer->partialRanking = true;
            } else {
                $available -= $extra;
            }
            $answer->fallback = null;
        }
    }

    private static function compare(Dependency $left, Dependency $right): int
    {
        foreach ([
            strcmp($left->sourceLogical()->toCanonical(), $right->sourceLogical()->toCanonical()),
            strcmp($left->targetLogical()->toCanonical(), $right->targetLogical()->toCanonical()),
            strcmp($left->source->toCanonical(), $right->source->toCanonical()),
            strcmp((string) $left->location->file()?->value(), (string) $right->location->file()?->value()),
            $left->location->line() <=> $right->location->line(),
            strcmp($left->type->value, $right->type->value),
        ] as $result) {
            if ($result !== 0) {
                return $result;
            }
        }

        return 0;
    }

    private static function cost(Dependency $edge): int
    {
        return 512 + 6 * (\strlen($edge->source->toCanonical()) + \strlen($edge->targetLogical()->toString())
            + \strlen((string) $edge->location->file()?->value()) + \strlen($edge->type->value));
    }

    /** @return array{declaration:string,target:string,file:string,line:int,kind:string}|null */
    public function site(): ?array
    {
        $edge = $this->first;
        if ($edge === null) {
            return null;
        }

        return [
            'declaration' => $edge->source->toCanonical(),
            'target' => $edge->targetLogical()->toString(),
            'file' => (string) $edge->location->file()?->value(),
            'line' => (int) $edge->location->line(),
            'kind' => $edge->type->value,
        ];
    }
}
