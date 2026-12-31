<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitAudit;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalOptionsQueries;

use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;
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
final readonly class CboOptions implements NamespaceLimitOptionsInterface
{
    use HierarchicalOptionsQueries;

    public static function audit(string $producer, string $channel): LimitAudit
    {
        return new LimitAudit($producer, $channel);
    }

    public function namespaceLimitsEnabled(): bool
    {
        return $this->namespace->enabled && $this->namespace->limits->entries !== [];
    }

    public function namespaceLimitHeads(): array
    {
        return $this->namespace->limits->heads();
    }

    public function __construct(
        public ClassCboOptions $class = new ClassCboOptions(),
        public NamespaceCboOptions $namespace = new NamespaceCboOptions(),
    ) {}

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        try {
            $class = ClassCboOptions::fromResolved($config->atLevel('class'));
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('class');
        }
        try {
            $namespace = NamespaceCboOptions::fromResolved($config->atLevel('namespace'));
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('namespace');
        }
        if (!$config->boolean('enabled', true)) {
            $class = new ClassCboOptions(enabled: false, warning: $class->warning, error: $class->error, scope: $class->scope);
            $namespace = new NamespaceCboOptions(enabled: false, warning: $namespace->warning, error: $namespace->error, minClassCount: $namespace->minClassCount, limits: $namespace->limits, warningSource: $namespace->warningSource, errorSource: $namespace->errorSource);
        }
        return new self(class: $class, namespace: $namespace);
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
