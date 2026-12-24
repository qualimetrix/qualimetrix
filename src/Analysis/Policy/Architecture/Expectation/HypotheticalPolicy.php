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
        $unknown = [];
        foreach ($project->ends() as $class) {
            $unknown[$class] = $this->unknownFrom($class, $supertypes);
        }
        $anywhere = array_values(array_unique(array_merge(...array_values($unknown))));
        $answers = [];
        foreach ($this->policy->prepareHypothetical($graph, $project->universe(), $stated, $this->packages->source)->all() as $view) {
            $registry = $view->registry();
            if (\in_array(AnswerVocabulary::UNASSIGNED, $registry->layerNames(), true)) {
                throw ConfigurationRefusal::aboutResolvedInput(
                    'Expectations use the word "unassigned" for "no layer", so a policy with a layer named "unassigned" cannot be tested. Rename the layer.',
                    'architecture',
                );
            }
            foreach ($unknown as $class => $itsOwn) {
                $path = SymbolPath::fromClassFqn($class);
                $possible = $registry->possibleOwners($path);
                $undecided = match (true) {
                    $itsOwn === [] => [],
                    \in_array($class, $itsOwn, true) => $registry->undecidedLayers($path),
                    // Attributes no run reads are a doubt `check` shares; what stays hangs on the ancestry.
                    default => $registry::evaluate($registry->layers, $registry->contextFactory()->build($path)->withHeaderRead())['undecided'],
                };
                // The existence of a template instance can hang on another class of the case.
                $hangsOnOthers = array_any($possible, static fn(?string $layer): bool => isset($registry->provisionalLayers[$layer ?? '']));
                $answers[$view->name()][$class] = $this->answer($registry->resolveLayer($path), [...$undecided, ...$possible], match (true) {
                    $undecided !== [] => $itsOwn,
                    $hangsOnOthers => $anywhere,
                    default => [],
                });
            }
        }

        return $answers;
    }

    /**
     * The layer is what `check` would assign. The answer is open only when `check`
     * would know more: over the code itself it reads every class of the project and
     * every package, and what it cannot answer even then is no doubt of the test.
     *
     * @param list<string|null> $possible
     * @param list<string> $missing the classes the answer hangs on
     */
    private function answer(?string $layer, array $possible, array $missing): LayerAnswer
    {
        $unread = array_filter($missing, $this->packages->own(...));

        return new LayerAnswer($layer, $possible, array_values(array_diff($missing, $unread)), array_values($unread));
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
