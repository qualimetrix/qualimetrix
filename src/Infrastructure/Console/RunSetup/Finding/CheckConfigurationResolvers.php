<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Finding;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;

use Qualimetrix\Infrastructure\Console\RunSetup\Execution\RunConfigurationPreparation;
use Qualimetrix\Reporting\Contract\OutputFormatResolverInterface;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusionsResolverInterface;

/** Resolves accepted run, exclusions, output and Finding configuration for check. */
final readonly class CheckConfigurationResolvers
{
    public function __construct(
        private RunConfigurationPreparation $runConfigurationPreparation,
        private ConfiguredFindingExclusionsResolverInterface $findingExclusionsResolver,
        private OutputFormatResolverInterface $outputFormatResolver,
        private FindingConfigurationPreparation $findingConfigurationPreparation,
    ) {}

    /**
     * @param Closure(Closure): void $protectInputs
     * @param Closure(string): void $bindFormat
     */
    public function resolve(ConfigurationDocument $document, Closure $protectInputs, Closure $bindFormat): CheckResolvedConfiguration
    {
        $run = $this->runConfigurationPreparation->resolve($document);
        $protectInputs($run->fileReadAs(...));
        $exclusions = $this->findingExclusionsResolver->resolve($document);
        $outputFormat = $this->outputFormatResolver->resolve($document);
        $bindFormat($outputFormat->value);
        $findingConfiguration = $this->findingConfigurationPreparation->resolve($document);
        return new CheckResolvedConfiguration($run, $exclusions, $outputFormat, $findingConfiguration);
    }
}
