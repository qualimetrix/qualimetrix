<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;

/** One selected permission. Only the smallest presentable site survives the walk. */
final class DirectionWitness
{
    private ?Dependency $first = null;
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

    public function observe(Dependency $edge, int $available, DirectionPopulation $population): void
    {
        $population->work->record([$edge->source->file->value(), $edge->location->file()?->value()]);
        if (!$population->verified($edge->source->toCanonical(), $edge->targetLogical())) {
            $this->uncertainty ??= 'The dependency lacks a verified internal declaration at one or both ends.';
            return;
        }
        $this->used = true;
        $this->rank($edge, $available);
    }

    private function rank(Dependency $edge, int $available): void
    {
        $line = $edge->location->line();
        $file = $edge->location->file()?->value();
        if ($line === null || $file === null || $line < 1 || self::cost($edge) > $available) {
            $this->partialRanking = true;
            return;
        }
        if ($this->first === null || self::compare($edge, $this->first) < 0) {
            $this->first = $edge;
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
