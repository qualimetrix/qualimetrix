<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class HypotheticalPolicy implements HypotheticalPolicyInterface
{
    public function __construct(private ArchitecturePolicy $policy, private ExternalSupertypeSourceInterface $packages) {}

    public function prepare(HypotheticalProject $project, DependencyGraphInterface $graph): array
    {
        $stated = array_fill_keys($project->stated, true);
        $answers = [];
        foreach ($this->policy->prepareHypothetical($graph, $project->universe(), $stated, $this->packages)->all() as $view) {
            $registry = $view->registry();
            if (\in_array(AnswerVocabulary::UNASSIGNED, $registry->layerNames(), true)) {
                throw ConfigurationRefusal::aboutResolvedInput(
                    'Expectations use the word "unassigned" for "no layer", so a policy with a layer named "unassigned" cannot be tested. Rename the layer.',
                    'architecture',
                );
            }
            foreach ($project->ends() as $class) {
                $path = SymbolPath::fromClassFqn($class);
                $answers[$view->name()][$class] = new LayerAnswer(
                    $registry->resolveLayer($path),
                    $registry->possibleOwners($path),
                    $registry->undecidedLayers($path),
                    $registry->chainStopsAt($path),
                );
            }
        }

        return $answers;
    }

    public function reset(): void
    {
        $this->policy->reset();
    }
}
