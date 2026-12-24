<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

/**
 * @phpstan-import-type Route from RouteEvidence
 * @phpstan-import-type Gap from RouteEvidence
 * @phpstan-import-type ReachBan from LayerPolicy
 */
final class ForbiddenRoutes
{
    /** @return array{routes:list<Route>,gaps:list<Gap>} */
    public static function evaluate(DependencyFactsInterface $graph, ViewSet $views, ReachOutput $output): array
    {
        $routes = $gaps = [];
        $index = null;
        foreach ($views->all() as $view) {
            foreach ($view->policy()->forbidReach as $ban) {
                $evidence = self::collect($graph, $view, $ban, new ReachWork($views->maxReachWork), $output, $index);
                array_push($routes, ...$evidence->routes());
                array_push($gaps, ...$evidence->gaps());
            }
        }
        usort($routes, RouteEvidence::compare(...));

        return ['routes' => $routes, 'gaps' => $gaps];
    }

    /** @param ReachBan $ban */
    private static function collect(
        DependencyFactsInterface $graph,
        ViewDefinition $view,
        array $ban,
        ReachWork $work,
        ReachOutput $output,
        ?ReachIndex &$shared,
    ): RouteEvidence {
        $registry = $view->registry();
        $evidence = new RouteEvidence($view->name(), $ban['name'], $work, $output);
        $index = null;
        $declared = [];
        foreach (RouteScope::expand($registry->layerNames(), $ban, $work) as $scope) {
            if ($index === null) {
                $index = $shared?->forOperation($work) ?? new ReachIndex($graph, $work);
                $shared ??= $index;
                $declared = self::declarations($graph, $work);
            }
            $boundaries = new RouteBoundaries($scope, $registry, $work);
            $boundaries->classify($graph->getAllDependencies(), $declared, $evidence);
            $boundaries->search($index, $evidence);
        }

        return $evidence;
    }

    /** @return array<string,true> */
    private static function declarations(DependencyFactsInterface $graph, ReachWork $work): array
    {
        $declared = [];
        foreach ($graph->getClassLikeDeclarations() as $fact) {
            $work->charge();
            $declared[$fact->logical->symbolPath->toString()] = true;
        }

        return $declared;
    }
}
