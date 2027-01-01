<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Architecture;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\PolicyExpectationsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\UnassignedClassLayerRequirementInterface;
use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;
use Qualimetrix\Infrastructure\DependencyInjection\Registration\EvidenceRegistration;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the Architecture policy capability and its public contracts.
 */
final class ArchitectureConfigurator implements ContainerConfiguratorInterface
{
    private const string ARCHITECTURE_POLICY = 'Qualimetrix\\Analysis\\Policy\\Architecture\\ArchitecturePolicy';
    private const string ARCHITECTURE_SECTION = 'Qualimetrix\\Analysis\\Policy\\Architecture\\Configuration\\ArchitectureSection';
    private const string LAYER_DECLARATION_VALIDATOR = 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerDeclaration\\LayerDeclarationValidator';
    private const string DIRECTION_USE_VALIDATOR = 'Qualimetrix\\Analysis\\Policy\\Architecture\\DirectionUse\\DirectionUseValidator';
    private const string LAYER_EVIDENCE_COLLECTOR = 'Qualimetrix\\Analysis\\Policy\\Architecture\\Observation\\LayerEvidenceCollector';
    private const string LAYER_VIOLATION_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerViolation\\LayerViolationRule';
    private const string INTERNAL_ACCESS_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\InternalAccess\\InternalAccessRule';
    private const string CONTRACT_LEAK_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\ContractLeak\\ContractLeakRule';
    private const string GROUP_CYCLE_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\GroupCycle\\GroupCycleRule';
    private const string LAYER_DECLARATION_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerDeclaration\\LayerDeclarationRule';
    private const string UNASSIGNED_CLASS_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\UnassignedClass\\UnassignedClassRule';
    private const string UNASSIGNED_CLASS_LAYER_REQUIREMENT = 'Qualimetrix\\Analysis\\Policy\\Architecture\\UnassignedClass\\UnassignedClassLayerRequirement';

    public function __construct(
        private readonly string $srcDir,
    ) {}

    public function configure(ContainerBuilder $container): void
    {
        $loader = EvidenceRegistration::loader($container, $this->srcDir);
        $rules = EvidenceRegistration::rules();
        foreach (['LayerViolation', 'InternalAccess', 'ContractLeak', 'GroupCycle', 'LayerDeclaration', 'DirectionUse', 'Movement', 'Reach', 'EntryPoint'] as $subject) {
            $loader->registerClasses(
                $rules,
                'Qualimetrix\\Analysis\\Policy\\Architecture\\' . $subject . '\\',
                $this->srcDir . '/Analysis/Policy/Architecture/' . $subject . '/*Rule.php',
            );
        }
        $container->register('Qualimetrix\\Analysis\\Policy\\Architecture\\Movement\\MovementResults');
        $container->register('Qualimetrix\\Analysis\\Policy\\Architecture\\Movement\\MovementPreparation')
            ->setArgument('$previousInstall', new Reference('movement.previous_supertypes'))
            ->setArgument('$results', new Reference('Qualimetrix\\Analysis\\Policy\\Architecture\\Movement\\MovementResults'));
        $container->setAlias(MovementPreparationInterface::class, 'Qualimetrix\\Analysis\\Policy\\Architecture\\Movement\\MovementPreparation');
        $container->register(self::ARCHITECTURE_POLICY)
            ->setArgument('$movement', new Reference('Qualimetrix\\Analysis\\Policy\\Architecture\\Movement\\MovementPreparation'))
            ->setAutowired(true);
        $container->register(self::ARCHITECTURE_SECTION)
            ->setAutoconfigured(true);
        $container->register(self::UNASSIGNED_CLASS_LAYER_REQUIREMENT);
        $container->setAlias(UnassignedClassLayerRequirementInterface::class, self::UNASSIGNED_CLASS_LAYER_REQUIREMENT);

        $this->registerLayerVerdicts($container);
        $loader->registerClasses(
            $rules,
            'Qualimetrix\\Analysis\\Policy\\Architecture\\UnassignedClass\\',
            $this->srcDir . '/Analysis/Policy/Architecture/UnassignedClass/*Rule.php',
        );
        $container->setAlias(ArchitecturePolicyConfiguratorInterface::class, self::ARCHITECTURE_POLICY)
            ->setPublic(true);
        $container->setAlias(LayerPolicyPreparationInterface::class, self::ARCHITECTURE_POLICY)
            ->setPublic(true);
        $container->setAlias(LayerAssignmentInspectorInterface::class, self::ARCHITECTURE_POLICY)
            ->setPublic(true);

        $container->register('Qualimetrix\\Analysis\\Policy\\Architecture\\Expectation\\PackageTypes')
            ->setArgument('$source', new Reference('policy_test.package_declarations'))
            ->setAutowired(true);
        $container->register(PolicyExpectationsInterface::class, 'Qualimetrix\\Analysis\\Policy\\Architecture\\Expectation\\PolicyExpectations')
            ->setAutowired(true);

        $container->register(HypotheticalPolicyInterface::class, 'Qualimetrix\\Analysis\\Policy\\Architecture\\Expectation\\HypotheticalPolicy')
            ->setAutowired(true);

        $container->register(AssignmentRecordsInterface::class, 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerAssignment\\Records\\AssignmentStream');
    }

    /**
     * Register observation and both validators before the unassigned-class
     * channel to preserve publication order. The validators must share the
     * collector: each needs the same final assignments even when the other
     * producer is disabled.
     */
    private function registerLayerVerdicts(ContainerBuilder $container): void
    {
        $options = EvidenceRegistration::ruleOptions(self::LAYER_VIOLATION_RULE);
        $declarationOptions = EvidenceRegistration::ruleOptions(self::LAYER_DECLARATION_RULE);
        $unassignedClassOptions = EvidenceRegistration::ruleOptions(self::UNASSIGNED_CLASS_RULE);

        // Named, because all gates share one parameter type and a swap would
        // still type-check while silencing `architecture.unassigned-class`.
        $container->register(self::LAYER_EVIDENCE_COLLECTOR)
            ->setArguments([
                '$layerViolation' => new ServiceClosureArgument($options),
                '$internalAccess' => new ServiceClosureArgument(EvidenceRegistration::ruleOptions(self::INTERNAL_ACCESS_RULE)),
                '$contractLeak' => new ServiceClosureArgument(EvidenceRegistration::ruleOptions(self::CONTRACT_LEAK_RULE)),
                '$groupCycle' => new ServiceClosureArgument(EvidenceRegistration::ruleOptions(self::GROUP_CYCLE_RULE)),
                '$unassignedClass' => new ServiceClosureArgument($unassignedClassOptions),
                '$layerDeclaration' => new ServiceClosureArgument($declarationOptions),
                '$processor' => new Reference(self::ARCHITECTURE_POLICY),
            ]);

        foreach ([self::DIRECTION_USE_VALIDATOR, self::LAYER_DECLARATION_VALIDATOR] as $validator) {
            $container->register($validator)
                ->setArguments([new Reference(self::LAYER_EVIDENCE_COLLECTOR)])
                ->setAutoconfigured(true)
                ->setAutowired(false)
                ->setLazy(true);
        }
    }
}
