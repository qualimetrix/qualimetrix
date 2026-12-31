<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitAudit;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalOptionsQueries;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionRefusal;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Options of the outgoing dependency limits.
 *
 * The levels take their numbers separately: one counts what a class depends on,
 * the other what a whole namespace does, so no number suits both.
 */
final readonly class EfferentOptions implements NamespaceLimitOptionsInterface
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
        public ClassEfferentOptions $class = new ClassEfferentOptions(),
        public NamespaceEfferentOptions $namespace = new NamespaceEfferentOptions(),
    ) {}

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        try {
            $class = ClassEfferentOptions::fromResolved($config->atLevel('class'));
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('class');
        }
        try {
            $namespace = NamespaceEfferentOptions::fromResolved($config->atLevel('namespace'));
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('namespace');
        }

        return new self(
            new ClassEfferentOptions(self::isLevelOn($config, 'class', $class), $class->warning, $class->error),
            new NamespaceEfferentOptions(self::isLevelOn($config, 'namespace', $namespace), $namespace->warning, $namespace->error, $namespace->limits, warningSource: $namespace->warningSource, errorSource: $namespace->errorSource),
        );
    }

    /**
     * Switching the rule on reaches every level that does not switch itself
     * off, so a limit written later for one level never silences the other.
     */
    private static function isLevelOn(ResolvedRuleOptionValues $config, string $level, ClassEfferentOptions|NamespaceEfferentOptions $options): bool
    {
        if (!$config->boolean('enabled', true)) {
            return false;
        }

        return $options->isEnabled()
            || ($config->node('enabled') !== null && $config->atLevel($level)->node('enabled') === null);
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return self::hierarchicalKeys([]);
    }

    /** @return array<string, class-string<LevelOptionsInterface>> */
    public static function levelOptionsClasses(): array
    {
        return [
            SymbolLevel::Class_->value => ClassEfferentOptions::class,
            SymbolLevel::Namespace_->value => NamespaceEfferentOptions::class,
        ];
    }

    /** @return non-empty-array<string, LevelOptionsInterface> */
    protected function levelOptions(): array
    {
        return ['class' => $this->class, 'namespace' => $this->namespace];
    }
}
