<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\Snapshot;

use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotBatchCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCreateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotListCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPruneCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotValidateCommand;
use Qualimetrix\Infrastructure\DependencyInjection\Console\Snapshot\Query\SnapshotQueryConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SnapshotConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        (new SnapshotCaptureConfigurator())->configure($container);
        self::history($container);
        (new SnapshotQueryConfigurator())->configure($container);
    }

    private static function history(ContainerBuilder $container): void
    {
        $container->register(SnapshotBatchCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotCreateCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotListCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotPruneCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotShowCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotValidateCommand::class)->setAutowired(true)->setPublic(true);
        $container->register(SnapshotExportCommand::class)->setAutowired(true)->setPublic(true);
    }
}
