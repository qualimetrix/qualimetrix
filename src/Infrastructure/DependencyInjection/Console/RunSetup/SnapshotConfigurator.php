<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\RunSetup;

use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Snapshot\Capture\ObservationAssembler;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCreateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** The observation uses the same pipeline and installed declarations as ordinary analysis. */
final class SnapshotConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        $container->setAlias(ObservedAnalysisInterface::class, AnalysisPipelineInterface::class);
        $container->register(InstallObservation::class)->setAutowired(true);
        $container->setAlias(InstallObservationInterface::class, InstallObservation::class);
        $container->register(ObservationAssembler::class);
        $container->setAlias(ObservationAssemblerInterface::class, ObservationAssembler::class);
        $container->register(SnapshotAnalysis::class)->setAutowired(true);
        $container->register(SnapshotSession::class)->setAutowired(true);
        $container->register(SnapshotCreateCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotShowCommand::class)->setAutowired(true)->setPublic(true);
    }
}
