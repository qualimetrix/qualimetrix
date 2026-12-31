<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Coupling;

use Qualimetrix\Analysis\Evidence\Coupling\Contract\Configuration\CouplingConfiguratorInterface;

use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;
use Qualimetrix\Infrastructure\DependencyInjection\Registration\EvidenceRegistration;
use Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\RuleOptionsCompilerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** Registers Coupling through its public configuration contract and exact roots. */
final class CouplingConfigurator implements ContainerConfiguratorInterface
{
    private const string ROOT_NAMESPACE = 'Qualimetrix\\Analysis\\Evidence\\Coupling\\';
    private const string ANALYSIS = self::ROOT_NAMESPACE . 'CouplingAnalysis';
    private const string SECTION = self::ROOT_NAMESPACE . 'Configuration\\CouplingSection';

    public function __construct(private readonly string $srcDir) {}

    public function configure(ContainerBuilder $container): void
    {
        $loader = EvidenceRegistration::loader($container, $this->srcDir);
        foreach ([
            ['', '{Abstractness}'],
            ['ClassRank\\', 'ClassRank/*'],
            ['', '{Coupling}'],
            ['Distance\\', 'Distance/*'],
            ['Rfc\\', 'Rfc/*'],
        ] as [$namespace, $root]) {
            $loader->registerClasses(
                EvidenceRegistration::collectors(),
                self::ROOT_NAMESPACE . $namespace,
                $this->srcDir . '/Analysis/Evidence/Coupling/' . $root . 'Collector.php',
            );
        }
        foreach (['' => '*', 'Cbo\\' => 'Cbo/*', 'Distance\\' => 'Distance/*', 'ClassRank\\' => 'ClassRank/*', 'Efferent\\' => 'Efferent/*', 'Instability\\' => 'Instability/*', 'UnmatchedFramework\\' => 'UnmatchedFramework/*'] as $namespace => $root) {
            $loader->registerClasses(
                EvidenceRegistration::rules(),
                self::ROOT_NAMESPACE . $namespace,
                $this->srcDir . '/Analysis/Evidence/Coupling/' . $root . 'Rule.php',
            );
        }

        foreach (['Cbo\\Cbo', 'Efferent\\Efferent'] as $prefix) {
            $rule = self::ROOT_NAMESPACE . $prefix . 'Rule';
            $container->register(self::ROOT_NAMESPACE . $prefix . 'LimitValidator')
                ->setArguments([new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule($rule))])
                ->setAutoconfigured(true)
                ->setAutowired(false)
                ->setLazy(true);
        }

        $container->register(self::ANALYSIS, self::ANALYSIS);
        $container->setAlias(CouplingConfiguratorInterface::class, self::ANALYSIS)
            ->setPublic(true);
        $container->register(self::SECTION)->setAutoconfigured(true);
    }
}
