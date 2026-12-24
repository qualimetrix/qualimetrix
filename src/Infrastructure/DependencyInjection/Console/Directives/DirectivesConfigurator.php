<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\Directives;

use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditInterface;

use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class DirectivesConfigurator implements ContainerConfiguratorInterface
{
    public function configure(ContainerBuilder $container): void
    {
        $container->register(AnswerDelivery::class)->setAutowired(true);
        $container->register(DirectivesCommand::class)
                    ->setArguments([
                        new Reference(DirectiveAuditInterface::class),
                        new Reference(AnalysisPreflight::class),
                        new Reference(AnswerDelivery::class),
                    ])
                    ->setPublic(true);
    }
}
