<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Finding;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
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
        // A refusal has no suppressed report. Keep one full import chain for all direction pairs.
        $longDirectionCause = null;
        $seed = $this->findingConfiguration->resolvedOptions?->policySeed(
            static function (string $owner, $channel, $level) use ($enablement, &$longDirectionCause): ?string {
                if ($owner !== ArchitectureChannels::DIRECTION_USE) {
                    return $enablement->policyOmission($owner, $channel, $level);
                }
                $cause = $longDirectionCause ?? $enablement->policyOmission($owner, $channel, $level);
                if ($cause === null || \strlen($cause) <= 256) {
                    return $cause;
                }
                $longDirectionCause = $cause;
                return 'see direction selection below';
            },
        );
        $source = implode(', ', $sources);
        if ($seed === null || $seed->required === 0) {
            return "Strict policy (source: $source, required: 0). Configure project obligations before enabling --strict-policy.";
        }
        $conflicts = $seed->conflicts();
        if ($conflicts !== []) {
            if ($longDirectionCause !== null) {
                $conflicts[] = "Direction selection: $longDirectionCause";
            }
            return "Strict policy (source: $source): " . implode('; ', $conflicts);
        }
        return null;
    }
}
