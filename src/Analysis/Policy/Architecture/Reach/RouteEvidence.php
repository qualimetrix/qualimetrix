<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Reach;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

/**
 * @phpstan-type Route array{view:string,ban:string,path:non-empty-list<Dependency>}
 * @phpstan-type Gap array{view:string,ban:string,edge:Dependency,ordinal:int}
 */
final class RouteEvidence
{
    /** @var list<Route> */
    private array $routes = [];
    /** @var array<int,Gap> */
    private array $gaps = [];

    public function __construct(
        private readonly string $view,
        private readonly string $ban,
        private readonly ReachWork $work,
        private readonly ReachOutput $output,
    ) {}

    /** @return array{string,string,string} */
    public static function identity(Dependency $edge): array
    {
        return [$edge->source->toCanonical(), $edge->targetLogical()->toCanonical(), $edge->type->value];
    }

    public function gap(int $ordinal, Dependency $edge): void
    {
        if (isset($this->gaps[$ordinal])) {
            return;
        }
        $this->work->charge();
        $this->output->reserveResult([$this->view, $this->ban]);
        $this->reserveIdentity($edge);
        $this->gaps[$ordinal] = ['view' => $this->view, 'ban' => $this->ban, 'edge' => $edge, 'ordinal' => $ordinal];
    }

    private function reserveIdentity(Dependency $edge): void
    {
        foreach (self::identity($edge) as $field) {
            $this->output->reserveText($field);
        }
    }

    public function route(Dependency $exit, Dependency $entry, ReachTree $tree, string $end): void
    {
        $this->work->charge(2);
        $this->output->reserveResult([$this->view, $this->ban, $this->view, $this->ban]);
        foreach ([$exit, $entry] as $edge) {
            $this->reserveIdentity($edge);
            $this->output->reserveHop($edge);
        }
        $middle = $tree->shortestPath($end, $this->output) ?? throw new LogicException('Missing reached endpoint.');
        // Proven owners determine exactly one concrete pair. Each boundary
        // identity occurs once in its group, regardless of its site count.
        $this->routes[] = ['view' => $this->view, 'ban' => $this->ban, 'path' => [$exit, ...array_column($middle, 'edge'), $entry]];
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }

    /** @return list<Gap> */
    public function gaps(): array
    {
        ksort($this->gaps);

        return array_values($this->gaps);
    }

    /**
     * @param Route $a
     * @param Route $b
     */
    public static function compare(array $a, array $b): int
    {
        return self::signature($a) <=> self::signature($b);
    }

    /**
     * @param Route $route
     *
     * @return array{string,string,array{string,string,string},array{string,string,string}}
     */
    private static function signature(array $route): array
    {
        $path = $route['path'];

        return [$route['view'], $route['ban'], self::identity($path[0]), self::identity($path[array_key_last($path)])];
    }
}
