<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Complexity;

use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;

use Qualimetrix\Infrastructure\DependencyInjection\Registration\EvidenceRegistration;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Registers the exact collector and rule roots owned by Complexity. */
final class ComplexityConfigurator implements ContainerConfiguratorInterface
{
    private const string ROOT_NAMESPACE = 'Qualimetrix\\Analysis\\Evidence\\Complexity\\';

    public function __construct(private readonly string $srcDir) {}

    public function configure(ContainerBuilder $container): void
    {
        $loader = EvidenceRegistration::loader($container, $this->srcDir);
        $loader->registerClasses(
            EvidenceRegistration::collectors(),
            self::ROOT_NAMESPACE,
            $this->srcDir . '/Analysis/Evidence/Complexity/**/*Collector.php',
        );
        $loader->registerClasses(
            EvidenceRegistration::rules(),
            self::ROOT_NAMESPACE,
            $this->srcDir . '/Analysis/Evidence/Complexity/**/*Rule.php',
        );
    }
}
