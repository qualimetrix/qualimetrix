<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * @phpstan-type Boundary array{edge:Dependency,owner:string}
 * @phpstan-type Groups array<string,array<string,Boundary>>
 */
final class RouteBoundaries
{
    /** @var Groups */
    private array $exits = [];
    /** @var Groups */
    private array $entries = [];
    /** @var array<string,RoutePosition> */
    private array $positions = [];

    public function __construct(
        private readonly RouteScope $scope,
        private readonly LayerRegistry $registry,
        private readonly ReachWork $work,
    ) {}

    /**
     * @param array<Dependency> $edges
     * @param array<string,true> $declared
     */
    public function classify(array $edges, array $declared, RouteEvidence $evidence): void
    {
        $ordinal = 0;
        foreach ($edges as $edge) {
            $this->work->charge();
            $from = $edge->sourceLogical()->toString();
            $to = $edge->targetLogical()->toString();
            $left = $this->positions[$from] ??= $this->position($edge->sourceLogical(), $declared);
            $right = $this->positions[$to] ??= $this->position($edge->targetLogical(), $declared);
            $source = $left->exitTo($right);
            $target = $right->entryFrom($left);
            if ($source !== null) {
                self::keep($this->exits, $to, $source, $edge);
            } elseif ($target !== null) {
                self::keep($this->entries, $from, $target, $edge);
            } elseif (!($left->interior() && $right->interior()) && $left->possibleStepTo($right)) {
                $evidence->gap($ordinal, $edge);
            }
            ++$ordinal;
        }
    }

    /** @param array<string,true> $declared */
    private function position(SymbolPath $symbol, array $declared): RoutePosition
    {
        $position = $this->scope->position($this->registry->possibleOwners($symbol), $this->work);

        return isset($declared[$symbol->toString()]) ? $position : $position->terminal();
    }

    /** @param Groups $groups */
    private static function keep(array &$groups, string $name, string $owner, Dependency $edge): void
    {
        $key = serialize(RouteEvidence::identity($edge));
        if (!isset($groups[$name][$key]) || ReachIndex::compareSites($edge, $groups[$name][$key]['edge']) < 0) {
            $groups[$name][$key] = ['edge' => $edge, 'owner' => $owner];
        }
    }

    public function search(ReachIndex $index, RouteEvidence $evidence): void
    {
        $forward = \count($this->exits) <= \count($this->entries);
        $direction = $forward ? 'forward' : 'reverse';
        $roots = $forward ? $this->exits : $this->entries;
        $ends = $forward ? $this->entries : $this->exits;
        foreach ($roots as $name => $group) {
            $tree = $index->multiSourceReach(
                [$name],
                fn(string $node): bool => $this->positions[$node]->interior(),
                direction: $direction,
            );
            foreach ($tree->names() as $end) {
                if (!isset($ends[$end])) {
                    continue;
                }
                foreach ($this->joins($group, $ends[$end], $direction) as [$exit, $entry]) {
                    $evidence->route($exit, $entry, $tree, $end);
                }
            }
        }
    }

    /**
     * @param array<string,Boundary> $roots
     * @param array<string,Boundary> $ends
     * @param 'forward'|'reverse' $direction
     *
     * @return iterable<array{Dependency,Dependency}>
     */
    private function joins(array $roots, array $ends, string $direction): iterable
    {
        [$exits, $entries] = $direction === 'forward' ? [$roots, $ends] : [$ends, $roots];
        foreach ($exits as $exit) {
            foreach ($entries as $entry) {
                $this->work->charge();
                if ($this->scope->connects($exit['owner'], $entry['owner'])) {
                    yield [$exit['edge'], $entry['edge']];
                }
            }
        }
    }
}
