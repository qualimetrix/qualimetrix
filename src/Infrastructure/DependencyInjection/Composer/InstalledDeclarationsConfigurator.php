<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Composer;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\ComparisonInstallInterface;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\Comparison\PreviousSupertypes;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Origin\PackageClassNames;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** Both graphs consult the install anchored by Design's parent reader. */
final class InstalledDeclarationsConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        $this->registerSpelling($container);
        $this->registerInstall($container);
        $this->registerPreviousReader($container);
    }

    private function registerSpelling(ContainerBuilder $container): void
    {
        $container->register(InstalledExternalClassSpelling::class)->setAutowired(true);
        $container->setAlias(ExternalClassSpellingInterface::class, InstalledExternalClassSpelling::class);
        $container->register('movement.previous_spelling', InstalledExternalClassSpelling::class)
            ->setArgument('$declarations', new Reference('movement.previous_supertypes'));
        $container->register(
            'movement.previous_graph_builder',
            'Qualimetrix\\Analysis\\Evidence\\DependencyModel\\DependencyGraphBuilder',
        )->setArgument('$externalClassSpelling', new Reference('movement.previous_spelling'));

    }

    private function registerInstall(ContainerBuilder $container): void
    {
        $container->register(ComparedInstall::class)->setAutowired(true);
        $container->setAlias(ComparisonInstallInterface::class, ComparedInstall::class);
        $container->register(DeclaredSupertypeReader::class)->setAutowired(true);
        $container->setAlias(ExternalSupertypeSourceInterface::class, DeclaredSupertypeReader::class)
            ->setPublic(true);
        $container->register(ClassOriginInterface::class, PackageClassNames::class)->setAutowired(true);
        $container->register('policy_test.package_declarations', DeclaredSupertypeReader::class)
            ->setAutowired(true)
            ->setArgument('$packagesOnly', true);
        $container->register('policy_test.package_spelling', InstalledExternalClassSpelling::class)
            ->setArgument('$declarations', new Reference('policy_test.package_declarations'));
        $container->register(
            'policy_test.graph_builder',
            'Qualimetrix\\Analysis\\Evidence\\DependencyModel\\DependencyGraphBuilder',
        )->setArgument('$externalClassSpelling', new Reference('policy_test.package_spelling'));
    }

    private function registerPreviousReader(ContainerBuilder $container): void
    {
        $container->register('movement.previous_reader', DeclaredSupertypeReader::class)
            ->setAutowired(true)
            ->setShared(false);
        $container->register('movement.previous_supertypes', PreviousSupertypes::class)
            ->setAutowired(true)
            ->setArgument('$factory', new ServiceClosureArgument(new Reference('movement.previous_reader')));
    }
}
