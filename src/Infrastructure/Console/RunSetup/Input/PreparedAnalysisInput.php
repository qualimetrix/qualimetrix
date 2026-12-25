<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Input;

use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;

/** Analysis and finding settings resolved from one configuration document. */
final readonly class PreparedAnalysisInput
{
    public function __construct(
        public RunConfiguration $runConfiguration,
        public FindingConfiguration $findingConfiguration,
        public ConfigurationDocument $document,
    ) {}
}
