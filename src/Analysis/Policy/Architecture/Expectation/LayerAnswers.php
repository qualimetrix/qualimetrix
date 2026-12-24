<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswersInterface;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Asks the prepared policy, then asks it again as if the unstated facts could be anything. */
final readonly class LayerAnswers implements LayerAnswersInterface
{
    public function __construct(private ArchitecturePolicy $policy) {}

    public function answers(HypotheticalProject $project, DependencyGraphInterface $graph): array
    {
        $prepared = $this->policy->getPreparedConfiguration() ?? throw new LogicException('Layer answers require a prepared policy.');
        $answers = [];
        foreach ($prepared->all() as $view) {
            foreach ($project->classes as $class) {
                $path = SymbolPath::fromClassFqn($class);
                $registry = $view->registry();
                $answers[$view->name()][$class] = new LayerAnswer($registry->resolveLayer($path), $registry->possibleOwners($path), [], $registry->chainStopsAt($path));
            }
        }

        return $project->unstated === [] ? $answers : $this->reopened($answers, $project, $graph);
    }

    /**
     * An answer about a class of the project that is closed only because its unstated facts were taken for none.
     *
     * @param array<string, array<string, LayerAnswer>> $answers
     *
     * @return array<string, array<string, LayerAnswer>>
     */
    private function reopened(array $answers, HypotheticalProject $project, DependencyGraphInterface $graph): array
    {
        foreach ($this->policy->viewsWithUnstatedFacts($graph, $project->universe(), $project->unstated)->all() as $view) {
            foreach ($answers[$view->name()] as $class => $answer) {
                $path = SymbolPath::fromClassFqn($class);
                $possible = $view->registry()->possibleOwners($path);
                if (!$answer->isOpen() && \count($possible) > 1 && $project->declares($class)) {
                    $answers[$view->name()][$class] = new LayerAnswer($view->registry()->resolveLayer($path), $possible, $project->unstatedBehind($class));
                }
            }
        }

        return $answers;
    }
}
