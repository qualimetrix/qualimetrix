<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class HypotheticalPolicy implements HypotheticalPolicyInterface
{
    public function __construct(private ArchitecturePolicy $policy, private PackageTypes $packages) {}

    public function prepare(HypotheticalProject $project, DependencyGraphInterface $graph): array
    {
        $stated = array_fill_keys($project->stated, true);
        $supertypes = $project->supertypes();
        $answers = [];
        foreach ($this->policy->prepareHypothetical($graph, $project->universe(), $stated, $project->attributes, $this->packages->source)->all() as $view) {
            $registry = $view->registry();
            if (\in_array(AnswerVocabulary::UNASSIGNED, $registry->layerNames(), true)) {
                throw ConfigurationRefusal::aboutResolvedInput(
                    'Expectations use the word "unassigned" for "no layer", so a policy with a layer named "unassigned" cannot be tested. Rename the layer.',
                    'architecture',
                );
            }
            foreach ($project->ends() as $class) {
                $path = SymbolPath::fromClassFqn($class);
                $answer = new LayerAnswer($registry->resolveLayer($path), $registry->possibleOwners($path), $registry->undecidedLayers($path));
                $answers[$view->name()][$class] = $answer->isOpen() ? $answer->lacking($this->unknownFrom($class, $supertypes), $this->hasUnknownAttributes($class, $project)) : $answer;
            }
        }

        return $answers;
    }

    /**
     * Names what the author has to state before the ancestry of a class is known.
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
            $above = $stated[$name] ?? $this->packages->above($name) ?? (PhpBuiltinClassRegistry::isBuiltin($name) ? [] : null);
            if ($above === null) {
                $unknown[] = $name;
            }
            array_push($names, ...array_diff($above ?? [], $names));
        }

        return array_values(array_unique($unknown));
    }

    /** Packages are read for ancestry alone. */
    private function hasUnknownAttributes(string $class, HypotheticalProject $project): bool
    {
        $declared = $this->packages->nameOf($class);

        return $declared !== null && !isset($project->attributes[$declared]);
    }

    public function reset(): void
    {
        $this->policy->reset();
    }
}
