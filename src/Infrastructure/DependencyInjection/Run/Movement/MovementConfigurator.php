<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Run\Movement;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\ComparisonInstallInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class MovementConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        // The parser and visitor retain the last file. Neither may escape a batch.
        $container->register('movement.traversal', 'Qualimetrix\\Analysis\\Run\\Collection\\DeclarationTraversal')
            ->setShared(false)
            ->setArguments([
                new Reference('movement.previous_parser'),
                new Reference('movement.previous_participant'),
                new Reference(DeclarationRegistrarFactory::class),
            ]);
        $container->register('movement.previous_graph', 'Qualimetrix\\Analysis\\Run\\Movement\\PreviousGraph')
            ->setArguments([
                new Reference('movement.previous_graph_builder'),
                new ServiceClosureArgument(new Reference('movement.traversal')),
            ]);
        $container->register('movement.comparison', 'Qualimetrix\\Analysis\\Run\\Movement\\MovementComparison')
            ->setArguments([
                new Reference(ComparisonInstallInterface::class),
                new Reference('movement.previous_graph'),
                new Reference(MovementPreparationInterface::class),
            ]);
    }
}
