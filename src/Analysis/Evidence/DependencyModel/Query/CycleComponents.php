<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Core\Graph\StronglyConnectedComponents;

/** @phpstan-type Component array{members: list<string>, omitted: int} */
final class CycleComponents
{
    /** @var array<string, array<string, string>> */
    private array $successors = [];

    public function __construct(private readonly Membership $membership) {}

    /** @param array<Dependency> $eligible */
    public function classes(array $eligible): void
    {
        foreach ($eligible as $edge) {
            $this->link('G' . $edge->sourceLogical()->toString(), 'G' . $edge->targetLogical()->toString());
        }
    }

    /**
     * G → S → T → G represents a projected crossing without expanding the
     * product of both membership lists. Separate roles prevent a class with
     * no group from connecting its incoming and outgoing dependencies.
     *
     * @param array<Dependency> $ordinary
     */
    public function crossings(array $ordinary): void
    {
        foreach ($ordinary as $edge) {
            $from = $edge->sourceLogical()->toString();
            $to = $edge->targetLogical()->toString();
            if (!$this->membership->crosses($from, $to)) {
                continue;
            }
            if (!isset($this->successors['S' . $from])) {
                foreach ($this->membership->forClass($from)['groups'] as $name) {
                    $this->link('G' . $name, 'S' . $from);
                }
            }
            if (!isset($this->successors['T' . $to])) {
                foreach ($this->membership->forClass($to)['groups'] as $name) {
                    $this->link('T' . $to, 'G' . $name);
                }
            }
            $this->link('S' . $from, 'T' . $to);
        }
    }

    private function link(string $from, string $to): void
    {
        $this->successors[$from][$to] = $to;
    }

    /** @return array{items: list<Component>, omitted: int, uncertain: bool, provisional: bool} */
    public function preview(int $limit): array
    {
        $components = StronglyConnectedComponents::of(
            array_keys($this->successors),
            fn(string $node): array => $this->successors[$node] ?? [],
        );
        $items = [];
        $total = 0;
        foreach ($components as $component) {
            // G sorts before both roles, so Core's representative and member order survive projection.
            $members = [];
            foreach ($component as $node) {
                if ($node[0] !== 'G') {
                    break;
                }
                $members[] = substr($node, 1);
            }
            if (\count($members) < 2) {
                continue;
            }
            ++$total;
            if ($total <= $limit) {
                $shown = \array_slice($members, 0, $limit);
                $items[] = ['members' => $shown, 'omitted' => \count($members) - \count($shown)];
            }
        }

        return ['items' => $items, 'omitted' => $total - \count($items)] + $this->membership->coverage();
    }
}
