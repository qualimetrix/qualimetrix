<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\Snapshot;

use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCreateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotListCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPruneCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotValidateCommand;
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
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SnapshotConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        (new SnapshotCaptureConfigurator())->configure($container);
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
        $container->register(SnapshotValidateCommand::class)->setAutowired(true)->setPublic(true);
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
