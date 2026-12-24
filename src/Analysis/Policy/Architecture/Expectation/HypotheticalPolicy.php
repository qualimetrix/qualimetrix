<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class HypotheticalPolicy implements HypotheticalPolicyInterface
{
    private CaseNames $names;

    public function __construct(private ArchitecturePolicy $policy, ClassOriginInterface $origin)
    {
        $this->names = new CaseNames($origin);
    }

    public function prepare(HypotheticalProject $project, DependencyGraphInterface $graph): array
    {
        $stated = array_fill_keys($project->stated, true);
        $unknown = fn(string $class): bool => !isset($stated[$class]) && $this->names->areAnalysed($class);
        $answers = [];
        foreach ($this->policy->prepareHypothetical($graph, $project->universe(), $unknown)->all() as $view) {
            foreach ($project->classes as $class) {
                $path = SymbolPath::fromClassFqn($class);
                $registry = $view->registry();
                $possible = $registry->possibleOwners($path);
                $stops = $registry->chainStopsAt($path);
                $unstated = array_values(array_filter($stops, $unknown));
                $unread = array_values(array_diff($stops, $unstated));
                // Only a package class may stay open for its attributes alone; a trait or a template instance names no cause.
                if (\count($possible) > 1 && $stops === [] && (isset($stated[$class]) || $unknown($class))) {
                    [$unstated, $unread] = $unknown($class) ? [[$class], []] : [[], ['an ancestor of ' . $class]];
                }
                $answers[$view->name()][$class] = new LayerAnswer($registry->resolveLayer($path), $possible, $unstated, $unread);
            }
        }

        return $answers;
    }

    public function reset(): void
    {
        $this->policy->reset();
    }
}
