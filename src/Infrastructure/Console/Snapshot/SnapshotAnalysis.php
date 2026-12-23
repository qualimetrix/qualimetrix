<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Open after invocation reset but before the first configuration or manifest read.
 *
 * @qmx-threshold coupling.instability 0.800001 -- Explicit creation opens one correlated configuration, installation and analysis observation.
 */
final readonly class SnapshotAnalysis
{
    public function __construct(
        private InstallObservationInterface $installs,
        private RuntimeConfigurator $runtime,
        private ObservedAnalysisInterface $analysis,
        private ExternalClassSpellingInterface $spelling,
        private ObservationAssemblerInterface $assembler,
    ) {}

    public function open(InputInterface $input, InstallLimits $limits): ?CaptureInvocation
    {
        $session = $this->installs->open($limits);
        if ($session === null) {
            return null;
        }

        return new CaptureInvocation(
            $this->runtime->observeNextConfiguration($input, $limits->maxEntries, $limits->maxBytes),
            $session,
            $this->analysis,
            $this->spelling,
            $this->assembler,
            $limits,
        );
    }
}
