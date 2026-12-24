<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\RunSetup;

use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Snapshot\Capture\ObservationAssembler;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCreateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotListCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPruneCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotCyclesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotDependentsCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotDepsCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotEdgesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotPathCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotConsumersCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotUnreachedCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotDiffCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotExplainCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The observation uses the same pipeline and installed declarations as ordinary analysis.
 *
 * @qmx-threshold coupling.cbo 27 -- The explicit service list binds one analysis pipeline to the entire snapshot command family.
 */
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
        $container->register(CurrentSnapshot::class)->setAutowired(true);
        $container->register(SnapshotSession::class)->setAutowired(true);
        self::history($container);
        self::graph($container);
        self::views($container);
    }

    private static function history(ContainerBuilder $container): void
    {
        $container->register(SnapshotCreateCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotListCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotPruneCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotShowCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotDiffCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotExportCommand::class)->setAutowired(true)->setPublic(true);
    }

    private static function graph(ContainerBuilder $container): void
    {
        $container->register(SnapshotDepsCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotDependentsCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotPathCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotConsumersCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotUnreachedCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotEdgesCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotCyclesCommand::class)->setAutowired(true)->setPublic(true);
    }

    private static function views(ContainerBuilder $container): void
    {
        $container->register(SnapshotAssignmentCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotExplainCommand::class)->setAutowired(true)->setPublic(true);
    }
}
