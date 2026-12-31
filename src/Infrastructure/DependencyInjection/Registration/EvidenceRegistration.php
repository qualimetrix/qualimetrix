<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Registration;

use Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\RuleOptionsCompilerPass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/** Creates fresh loaders and prototypes for exact evidence registration. */
final class EvidenceRegistration
{
    public static function loader(ContainerBuilder $container, string $srcDir): PhpFileLoader
    {
        return new PhpFileLoader($container, new FileLocator($srcDir));
    }

    public static function collectors(): Definition
    {
        return (new Definition())->setAutoconfigured(true)->setAutowired(true);
    }

    /** @param array<string, string> $roots namespace suffix => resource stem */
    public static function registerCollectorRoots(
        PhpFileLoader $loader,
        string $namespace,
        string $resourceDir,
        array $roots,
    ): void {
        foreach ($roots as $namespaceSuffix => $resourceStem) {
            $loader->registerClasses(
                self::collectors(),
                $namespace . $namespaceSuffix,
                $resourceDir . '/' . $resourceStem . 'Collector.php',
            );
        }
    }

    /** Resolve the exact producer-specific service shared with its validator. */
    public static function ruleOptions(string $rule): Reference
    {
        return new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule($rule));
    }

    public static function rules(): Definition
    {
        return (new Definition())->setAutoconfigured(true)->setAutowired(false)->setLazy(true);
    }
}
