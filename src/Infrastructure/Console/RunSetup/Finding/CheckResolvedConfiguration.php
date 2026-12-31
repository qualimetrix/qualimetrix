<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Finding;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;

use Qualimetrix\Infrastructure\Console\RunSetup\Execution\ResolvedRunConfiguration;
use Qualimetrix\Reporting\Contract\OutputFormat;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusions;

/** The accepted run, exclusions, reporting format and Finding configuration from one document. */
final readonly class CheckResolvedConfiguration
{
    public function __construct(
        public ResolvedRunConfiguration $run,
        public ConfiguredFindingExclusions $findingExclusions,
        public OutputFormat $outputFormat,
        public FindingConfiguration $findingConfiguration,
    ) {}

    /**
     * @param list<string> $aliases
     * @param list<string> $sources
     */
    public function strictPolicyRefusal(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Input\InputDefinition $definition, array $aliases, array $sources): ?string
    {
        $conflict = StrictPolicy::conflict($input, $definition, $aliases);
        if ($conflict !== null) {
            return $conflict;
        }
        $enablement = $this->findingConfiguration->enablement ?? throw new LogicException('Missing rule selection.');
        $seed = $this->findingConfiguration->resolvedOptions?->policySeed($enablement->policyOmission(...));
        $source = implode(', ', $sources);
        if ($seed === null || $seed->required === 0) {
            return "Strict policy (source: $source, required: 0). Configure project obligations before enabling --strict-policy.";
        }
        $conflicts = $seed->conflicts();
        if ($conflicts !== []) {
            return "Strict policy (source: $source): " . implode('; ', $conflicts);
        }
        return null;
    }
}
