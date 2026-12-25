<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Console\PolicyTest;

use Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement\ArchitectureJudgementInterface;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyNotices;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestCommand;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestRun;
use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class PolicyTestConfigurator implements ContainerConfiguratorInterface
{
    private const string JUDGEMENT = 'Qualimetrix\\Analysis\\Run\\ArchitectureJudgement\\ArchitectureJudgement';

    public function configure(ContainerBuilder $container): void
    {
        $container->register(ArchitectureJudgementInterface::class, self::JUDGEMENT)->setAutowired(true)
            ->setArgument('$graphBuilder', new Reference('policy_test.graph_builder'));
        $container->register(PolicyNotices::class)->setAutowired(true);
        $container->register(PolicyTestRun::class)->setAutowired(true);
        $container->register(PolicyTestCommand::class)->setAutowired(true)->setPublic(true);
    }
}
