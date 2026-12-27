<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\CapabilityState;

use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfiguration;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\Coupling\Contract\Configuration\FrameworkNamespaces;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleChannelRegistryInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;

/** Complete pure analysis preparation, committed only after every owner accepts. */
final readonly class PreparedAnalysisRuntimeConfiguration
{
    public function __construct(
        public FindingConfiguration $findingConfiguration,
        public LcomCollectionConfiguration $lcomConfiguration,
        public ResolvedArchitecturePolicyInterface $architecturePolicy,
        public ResolvedComputedMetricDefinitions $computedMetrics,
        public FrameworkNamespaces $frameworkNamespaces,
        public RuleChannelRegistryInterface $channels,
    ) {}

    /** @return list<ArchitectureConfigurationWarning> */
    public function architectureWarnings(): array
    {
        return $this->architecturePolicy->warnings();
    }
}
