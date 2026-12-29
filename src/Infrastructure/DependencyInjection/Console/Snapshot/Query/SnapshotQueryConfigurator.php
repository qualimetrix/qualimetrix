<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\Snapshot\Query;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotCyclesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotDependentsCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotDepsCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotEdgesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotPathCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Metrics\SnapshotMetricsRankCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Metrics\SnapshotMetricsShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotConsumersCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotUnreachedCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotDiffCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotExplainCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SnapshotQueryConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        $container->register(SnapshotDiffCommand::class)->setAutowired(true)->setPublic(true);
        self::graph($container);
        self::views($container);
        self::metrics($container);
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

    private static function metrics(ContainerBuilder $container): void
    {
        $container->register(SnapshotMetricsShowCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotMetricsRankCommand::class)->setAutowired(true)->setPublic(true);
    }
}
