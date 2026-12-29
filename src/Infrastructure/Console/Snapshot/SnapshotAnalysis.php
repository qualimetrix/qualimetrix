<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Symfony\Component\Console\Input\InputInterface;

/** Open after invocation reset but before the first configuration or manifest read. */
final readonly class SnapshotAnalysis
{
    /** @param Closure(Closure(): void): (Closure(): void) $registerExhaustion */
    public function __construct(
        private InstallObservationInterface $installs,
        private RuntimeConfigurator $runtime,
        private ObservedAnalysisInterface $analysis,
        private ExternalClassSpellingInterface $spelling,
        private ObservationAssemblerInterface $assembler,
        private ErrorStream $diagnostics,
        public Closure $registerExhaustion,
    ) {}

    public function observes(object $pipeline): bool
    {
        return $pipeline === $this->analysis;
    }

    public function protectInstallation(): Closure
    {
        return $this->diagnostics->channels()->protectedFiles->observeInput(...);
    }

    public function open(InputInterface $input, InstallLimits $limits): ?CaptureInvocation
    {
        $session = $this->installs->open($limits, $this->protectInstallation());
        if ($session === null) {
            return null;
        }

        $configuration = $this->runtime->observeNextConfiguration($input, $limits->maxEntries, $limits->maxBytes);

        return new CaptureInvocation(
            $configuration,
            $session,
            $this->analysis,
            $this->spelling,
            $this->assembler,
            $limits,
            new InvocationScope($configuration, $limits),
        );
    }
}
