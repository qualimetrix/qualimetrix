<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\Architecture;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryFactoryInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\UnassignedClassLayerRequirementInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Infrastructure\Console\Invocation\Configuration\Diagnostics\AnalysisPreflightProfile;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Qualimetrix\Infrastructure\DependencyInjection\Configurator\ContainerConfiguratorInterface;
use Qualimetrix\Infrastructure\DependencyInjection\Registration\EvidenceRegistration;
use Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\RuleOptionsCompilerPass;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the Architecture policy capability and its public contracts.
 *
 * @qmx-threshold coupling.cbo 21 -- The assignment codec binding belongs to the same composition root as the live view policy.
 */
final class ArchitectureConfigurator implements ContainerConfiguratorInterface
{
    private const string ARCHITECTURE_POLICY = 'Qualimetrix\\Analysis\\Policy\\Architecture\\ArchitecturePolicy';
    private const string ARCHITECTURE_SECTION = 'Qualimetrix\\Analysis\\Policy\\Architecture\\Configuration\\ArchitectureSection';
    private const string LAYER_ASSIGNMENT_COMMAND = 'Qualimetrix\\Infrastructure\\Console\\LayerAssignment\\LayerAssignmentCommand';
    private const string LAYER_ASSIGNMENT_RESOLVER = 'Qualimetrix\\Infrastructure\\Console\\LayerAssignment\\LayerAssignmentResolver';
    private const string LAYER_DECLARATION_VALIDATOR = 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerDeclaration\\LayerDeclarationValidator';
    private const string LAYER_EVIDENCE_COLLECTOR = 'Qualimetrix\\Analysis\\Policy\\Architecture\\Observation\\LayerEvidenceCollector';
    private const string LAYER_VIOLATION_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerViolation\\LayerViolationRule';
    private const string INTERNAL_ACCESS_RULE = 'Qualimetrix\\Analysis\\Policy\\Architecture\\InternalAccess\\InternalAccessRule';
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
        foreach (['LayerViolation', 'InternalAccess', 'GroupCycle', 'LayerDeclaration', 'Movement'] as $subject) {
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

        $this->registerLayerAssignment($container);
    }

    private function registerLayerAssignment(ContainerBuilder $container): void
    {
        $container->register(AssignmentRecordsInterface::class, 'Qualimetrix\\Analysis\\Policy\\Architecture\\LayerAssignment\\Records\\AssignmentStream');
        $container->register(self::LAYER_ASSIGNMENT_RESOLVER)
            ->setArguments([
                new Reference(CollectionOrchestratorInterface::class),
                new Reference(DependencyGraphBuilderInterface::class),
                new Reference(LayerAssignmentInspectorInterface::class),
                new Reference(MetricRepositoryFactoryInterface::class),
                new Reference(ProjectFilesInterface::class),
            ]);
        $container->register(AnalysisPreflightProfile::class)
            ->setFactory([AnalysisPreflightProfile::class, 'analysis']);
        $container->register(self::LAYER_ASSIGNMENT_COMMAND)
            ->setArguments([
                new Reference(AnalysisPreflight::class),
                new Reference(AnalysisPreflightProfile::class),
                new Reference(self::LAYER_ASSIGNMENT_RESOLVER),
                new Reference(RefusalPresenter::class),
            ])
            ->setPublic(true);
    }

    /** Registers observation and the validator before the unassigned-class channel to preserve published order. */
    private function registerLayerVerdicts(ContainerBuilder $container): void
    {
        $options = new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule(self::LAYER_VIOLATION_RULE));
        $declarationOptions = new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule(self::LAYER_DECLARATION_RULE));
        $unassignedClassOptions = new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule(self::UNASSIGNED_CLASS_RULE));

        // Named, because all gates share one parameter type and a swap would
        // still type-check while silencing `architecture.unassigned-class`.
        $container->register(self::LAYER_EVIDENCE_COLLECTOR)
            ->setArguments([
                '$layerViolation' => new ServiceClosureArgument($options),
                '$internalAccess' => new ServiceClosureArgument(new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule(self::INTERNAL_ACCESS_RULE))),
                '$groupCycle' => new ServiceClosureArgument(new Reference(RuleOptionsCompilerPass::optionsServiceIdForRule(self::GROUP_CYCLE_RULE))),
                '$unassignedClass' => new ServiceClosureArgument($unassignedClassOptions),
                '$layerDeclaration' => new ServiceClosureArgument($declarationOptions),
                '$processor' => new Reference(self::ARCHITECTURE_POLICY),
            ]);

        $container->register(self::LAYER_DECLARATION_VALIDATOR)
            ->setArguments([new Reference(self::LAYER_EVIDENCE_COLLECTOR)])
            ->setAutoconfigured(true)
            ->setAutowired(false)
            ->setLazy(true);
    }
}
