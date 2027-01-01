<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Mismatch;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusions;

/** What the configuration keeps the test from seeing, said even when every expectation holds. */
final readonly class PolicyNotices
{
    public function __construct(
        private RuleExecutionInterface $execution,
        private RuleConfigurationInterface $rules,
        private ClassOriginInterface $origin,
    ) {}

    /** @return list<string> */
    public function about(ConfiguredFindingExclusions $exclusions): array
    {
        $notices = [];
        if ($this->rules->resolvedOptions()->hasObligation(ArchitectureChannels::REQUIRED_ROOT)) {
            $notices[] = 'Hypothetical classes have no source files. Run check --strict-policy to verify required_roots and their exceptions.';
        }
        if ($this->rules->resolvedOptions()->hasObligation(ArchitectureChannels::DIRECTION_USE)) {
            $notices[] = 'Hypothetical dependencies cannot establish use of a permission. Run check --strict-policy to verify require_use.';
        }
        if ($exclusions->suppressPaths !== []) {
            $notices[] = 'The root "suppress_paths" is not applied: hypothetical classes have no files.';
        }
        $active = array_column($this->execution->allRules(), 'active', 'name');
        foreach (ArchitectureChannels::EXPECTATION_PRODUCERS as $rule) {
            if (!$active[$rule]) {
                $notices[] = \sprintf('%s is disabled or not selected, so it objects to nothing.', $rule);
            }
            if ($this->rules->pathExclusions($rule) !== []) {
                $notices[] = \sprintf('"suppress_paths" of %s is not applied: hypothetical classes have no files.', $rule);
            }
        }
        if (!$this->origin->knowsPackages()) {
            $notices[] = 'No installed Composer packages were found, so names are told apart by the prefixes of the project alone.';
        }

        return $notices;
    }

    /**
     * @param array<string, array<string, LayerAnswer>> $layers view => class => answer
     * @param list<Mismatch> $mismatches
     *
     * @return list<string>
     */
    public function aboutCase(ExpectationCase $case, array $layers, array $mismatches): array
    {
        $first = $case->classes[0];
        $last = $case->classes[\count($case->classes) - 1];
        $notices = [];
        foreach (array_diff($case->classes, $case->project->stated) as $class) {
            if (!$this->origin->belongsToProject($class) && !$this->origin->belongsToPackage($class)) {
                $notices[] = \sprintf('Neither the project nor an installed package claims %s; it was judged as a class of the project. Check the spelling, or install its package.', $class);
            }
        }
        if ($mismatches === [] && $first !== $last && !\in_array('unassigned', $case->expected, true)
            && !array_any(array_map(null, array_column($layers, $first), array_column($layers, $last)), static fn(array $ends): bool => array_all($ends, static fn(?LayerAnswer $answer): bool => $answer?->layer !== null))) {
            $notices[] = \sprintf('No single view has a layer for both %s and %s, so no view judged the two together.', $first, $last);
        }

        return $notices;
    }
}
