<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\OccurrenceSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\BreadthFirst;

/** Ordinary occurrences in both directions, indexed once per operation. */
final readonly class ReachIndex
{
    /** @var array<string, list<Dependency>> */
    private array $outgoing;

    /** @var array<string, list<Dependency>> */
    private array $incoming;

    public function __construct(DependencyFactsInterface $facts, private ReachWork $budget)
    {
        $outgoing = $incoming = [];
        foreach ($facts->getClassLikeDeclarations() as $fact) {
            $budget->charge();
            $outgoing[$fact->logical->symbolPath->toString()] = [];
        }
        foreach ($facts->getAllDependencies() as $edge) {
            $budget->charge();
            $from = $edge->sourceLogical()->toString();
            if (!isset($outgoing[$from])) {
                throw new InvalidArgumentException('Reach requires declared dependency sources.');
            }
            $outgoing[$from][] = $edge;
            $incoming[$edge->targetLogical()->toString()][] = $edge;
        }
        self::order($outgoing);
        self::order($incoming);
        $this->outgoing = $outgoing;
        $this->incoming = $incoming;
    }

    /** @param array<string, list<Dependency>> $adjacency */
    private static function order(array &$adjacency): void
    {
        foreach ($adjacency as &$edges) {
            if (\count($edges) > 1) {
                usort($edges, self::compareSites(...));
            }
        }
    }

    public static function compareSites(Dependency $a, Dependency $b): int
    {
        $order = OccurrenceSite::compare($a, $b);
        if ($order !== 0) {
            return $order;
        }

        return [
            $a->source->toCanonical(), $a->shape->value ?? '', $a->attributeSite->value ?? '',
            $a->describesNestedAnonymousClass, $a->interfaceExtends,
        ] <=> [
            $b->source->toCanonical(), $b->shape->value ?? '', $b->attributeSite->value ?? '',
            $b->describesNestedAnonymousClass, $b->interfaceExtends,
        ];
    }

    /**
     * Use canonical graph spellings (SymbolPath::toString). Both filters must be stable.
     * Reverse roots may be terminal targets resolved by a graph question.
     *
     * @param iterable<string> $roots
     * @param (callable(string): bool)|null $admitNode
     * @param (callable(Dependency): bool)|null $admitEdge
     * @param 'forward'|'reverse' $direction
     */
    public function multiSourceReach(
        iterable $roots,
        ?callable $admitNode = null,
        ?callable $admitEdge = null,
        string $direction = 'forward',
        ?int $depth = null,
    ): ReachTree {
        if (!\in_array($direction, ['forward', 'reverse'], true) || ($depth !== null && $depth < 0)) {
            throw new InvalidArgumentException('Invalid reach direction or depth.');
        }
        $search = new BreadthFirst($this->budget, $direction, $admitNode, $admitEdge);
        foreach ($roots as $root) {
            if ($direction === 'forward' && !isset($this->outgoing[$root])) {
                throw new InvalidArgumentException('Forward reach requires declared roots.');
            }
            $search->seed($root);
        }

        return $search->walk($this->outgoing, $this->incoming, $depth);
    }
}
