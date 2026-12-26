<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\Manual;

use Qualimetrix\Infrastructure\Console\Manual\ArticlePrinter;
use Qualimetrix\Infrastructure\Console\Manual\ManCommand;
use Qualimetrix\Infrastructure\Console\Manual\ManualCommandLine;
use Qualimetrix\Infrastructure\Console\Manual\ManualDesk;
use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\Rendering\CompactRenderer;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class ManualConfigurator implements ContainerConfiguratorInterface
{
    public function configure(ContainerBuilder $container): void
    {
        self::registerTexts($container);
        self::registerCommand($container);
    }

    private static function registerTexts(ContainerBuilder $container): void
    {
        $container->register(ManualLibrary::class)
            ->setArguments([\dirname(__DIR__, 5) . '/manual']);
        $container->register(ManualIndex::class)
            ->setAutowired(true);
        $container->register(CompactRenderer::class)
            ->setArguments([new Reference(ManualCommandLine::class)]);
    }

    private static function registerCommand(ContainerBuilder $container): void
    {
        $container->register(ManualCommandLine::class)
            ->setAutowired(true);
        $container->register(ArticlePrinter::class)
            ->setAutowired(true);
        $container->register(ManualDesk::class)
            ->setAutowired(true);
        $container->register(ManCommand::class)
            ->setAutowired(true)
            ->setPublic(true);
    }
}
