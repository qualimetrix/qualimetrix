<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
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
}
