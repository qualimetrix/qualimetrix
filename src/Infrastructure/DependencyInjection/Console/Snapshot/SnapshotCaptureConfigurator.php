<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\Snapshot;

use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Snapshot\Capture\ObservationAssembler;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** Capture shares the check pipeline, installed declarations and exhaustion handler. */
final class SnapshotCaptureConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        $container->setAlias(ObservedAnalysisInterface::class, AnalysisPipelineInterface::class);
        $container->register(InstallObservation::class)->setAutowired(true);
        $container->setAlias(InstallObservationInterface::class, InstallObservation::class);
        $container->register(ObservationAssembler::class);
        $container->setAlias(ObservationAssemblerInterface::class, ObservationAssembler::class);
        $container->register(SnapshotAnalysis::class)->setAutowired(true)
            ->setArgument('$registerExhaustion', new Reference('console.exhaustion-cleanup'));
        $container->register(CurrentSnapshot::class)->setAutowired(true);
        $container->register(SnapshotSession::class)->setAutowired(true);
    }
}
