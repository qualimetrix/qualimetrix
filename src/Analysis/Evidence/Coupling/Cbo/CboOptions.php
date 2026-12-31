<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitedCoupling;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitMetric;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceObligations;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalOptionsQueries;

use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionRefusal;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionWordSet;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Options for CboRule (hierarchical).
 *
 * Supports class and namespace levels for CBO thresholds.
 */
final readonly class CboOptions extends LimitedCoupling
{
    use HierarchicalOptionsQueries;

    protected function namespaceOptions(): NamespaceCboOptions
    {
        return $this->namespace;
    }

    public const string PRODUCER = LimitMetric::Cbo->value;
    public const string AUDIT = LimitMetric::CBO_AUDIT;

    public function __construct(
        public ClassCboOptions $class = new ClassCboOptions(),
        public NamespaceCboOptions $namespace = new NamespaceCboOptions(),
        NamespaceObligations $obligations = new NamespaceObligations(),
    ) {
        parent::__construct($obligations, LimitMetric::Cbo);
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        try {
            $class = ClassCboOptions::fromResolved($config->atLevel('class'));
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('class');
        }
        try {
            $namespace = NamespaceCboOptions::fromResolved($config->atLevel('namespace'));
            $authored = $config->authored();
            $project = $authored->projectPolicy();
            $namespace->validateSelection($authored);
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('namespace');
        }
        $required = $project === $authored ? $namespace : self::projectNamespace($project);
        $obligations = NamespaceObligations::resolve(
            $config->producer,
            self::AUDIT,
            $project->boolean('enabled', true) ? $required : null,
            $authored->boolean('enabled', true) ? $namespace : null,
        );
        if (!$config->boolean('enabled', true)) {
            $class = new ClassCboOptions(enabled: false, warning: $class->warning, error: $class->error, scope: $class->scope);
            $namespace = new NamespaceCboOptions(enabled: false, warning: $namespace->warning, error: $namespace->error, minClassCount: $namespace->minClassCount, limits: $namespace->limits);
        }
        return new self(class: $class, namespace: $namespace, obligations: $obligations);
    }

    private static function projectNamespace(ResolvedRuleOptionValues $project): NamespaceCboOptions
    {
        try {
            $required = NamespaceCboOptions::fromResolved($project->atLevel('namespace'));
            $required->validateSelection($project);
            return $required;
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('namespace')->inProject();
        }
    }

    /** Root warning/error shorthands spread into both declared level bands. */
    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return self::hierarchicalKeys([
            'error' => RuleOptionShape::integer()->orNull(),
            'scope' => RuleOptionShape::words(RuleOptionWordSet::of('all', 'application'))->orNull(),
            'threshold' => RuleOptionShape::integer()->orNull(),
            'warning' => RuleOptionShape::integer()->orNull(),
        ])
            ->spreadingInto('threshold', ['class.threshold', 'namespace.threshold'])
            ->spreadingInto('warning', ['class.warning', 'namespace.warning'])
            ->spreadingInto('error', ['class.error', 'namespace.error'])
            ->spreadingInto('scope', ['class.scope']);
    }

    /**
     * @return array<string, class-string<LevelOptionsInterface>>
     */
    public static function levelOptionsClasses(): array
    {
        return [
            SymbolLevel::Class_->value => ClassCboOptions::class,
            SymbolLevel::Namespace_->value => NamespaceCboOptions::class,
        ];
    }

    /** @return non-empty-array<string, LevelOptionsInterface> */
    protected function levelOptions(): array
    {
        return ['class' => $this->class, 'namespace' => $this->namespace];
    }

}
