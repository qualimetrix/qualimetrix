<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class HypotheticalPolicy implements HypotheticalPolicyInterface
{
    public function __construct(private ArchitecturePolicy $policy, private PackageTypes $packages) {}

    public function prepare(HypotheticalProject $project, DependencyGraphInterface $graph): array
    {
        $stated = array_fill_keys($project->stated, true);
        $supertypes = $project->supertypes();
        $answers = [];
        foreach ($this->policy->prepareHypothetical($graph, $project->universe(), $stated, $this->packages->source)->all() as $view) {
            $registry = $view->registry();
            if (\in_array(AnswerVocabulary::UNASSIGNED, $registry->layerNames(), true)) {
                throw ConfigurationRefusal::aboutResolvedInput(
                    'Expectations use the word "unassigned" for "no layer", so a policy with a layer named "unassigned" cannot be tested. Rename the layer.',
                    'architecture',
                );
            }
            foreach ($project->ends() as $class) {
                $path = SymbolPath::fromClassFqn($class);
                $answers[$view->name()][$class] = new LayerAnswer($registry->resolveLayer($path), $registry->possibleOwners($path), $registry->undecidedLayers($path));
            }
        }

        foreach ($answers as $view => $classes) {
            foreach (array_filter($classes, static fn(LayerAnswer $answer): bool => $answer->isOpen()) as $class => $open) {
                $unknown = $this->unknownFrom($class, $supertypes);
                $unread = array_filter($unknown, $this->packages->own(...));
                $answers[$view][$class] = new LayerAnswer($open->layer, $open->possible, $open->undecided, array_values(array_diff($unknown, $unread)), array_values($unread));
            }
        }

        return $answers;
    }

    /**
     * Names what has to be stated or installed before the ancestry of a class is known.
     *
     * @param array<string, list<string>> $stated
     *
     * @return list<string> the class itself or types above it
     */
    private function unknownFrom(string $class, array $stated): array
    {
        $unknown = [];
        $names = [$class];
        // The list grows while it is walked, and a name already on it is not added again.
        for ($index = 0; isset($names[$index]); ++$index) {
            $name = $names[$index];
            $above = $stated[$name] ?? $this->packages->above($name);
            if ($above === null) {
                $unknown[] = $name;
            }
            array_push($names, ...array_diff($above ?? [], $names));
        }

        return array_values(array_unique($unknown));
    }

    public function reset(): void
    {
        $this->policy->reset();
    }
}
