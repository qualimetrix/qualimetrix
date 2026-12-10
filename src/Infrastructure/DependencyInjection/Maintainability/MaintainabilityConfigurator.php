<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Maintainability;

use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;

use Qualimetrix\Infrastructure\DependencyInjection\Registration\EvidenceRegistration;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Registers the exact collector and rule roots owned by Maintainability. */
final class MaintainabilityConfigurator implements ContainerConfiguratorInterface
{
    private const string ROOT_NAMESPACE = 'Qualimetrix\\Analysis\\Evidence\\Maintainability\\';

    public function __construct(private readonly string $srcDir) {}

    public function configure(ContainerBuilder $container): void
    {
        $loader = EvidenceRegistration::loader($container, $this->srcDir);
        EvidenceRegistration::registerCollectorRoots(
            $loader,
            self::ROOT_NAMESPACE,
            $this->srcDir . '/Analysis/Evidence/Maintainability',
            ['Halstead\\' => 'Halstead/*', '' => '*'],
        );
        $loader->registerClasses(
            EvidenceRegistration::rules(),
            self::ROOT_NAMESPACE,
            $this->srcDir . '/Analysis/Evidence/Maintainability/*Rule.php',
        );
    }
}
