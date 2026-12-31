<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitedCoupling;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitMetric;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceObligations;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalOptionsQueries;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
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
final readonly class EfferentOptions extends LimitedCoupling
{
    use HierarchicalOptionsQueries;

    protected function namespaceOptions(): NamespaceEfferentOptions
    {
        return $this->namespace;
    }

    public const string PRODUCER = LimitMetric::Efferent->value;
    public const string AUDIT = LimitMetric::CE_AUDIT;

    public function __construct(
        public ClassEfferentOptions $class = new ClassEfferentOptions(),
        public NamespaceEfferentOptions $namespace = new NamespaceEfferentOptions(),
        NamespaceObligations $obligations = new NamespaceObligations(),
    ) {
        parent::__construct($obligations, LimitMetric::Efferent);
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        try {
            $class = ClassEfferentOptions::fromResolved($config->atLevel('class'));
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('class');
        }
        try {
            $authored = $config->authored();
            $project = $authored->projectPolicy();
            $namespace = self::authoredNamespace($authored);
        } catch (RuleOptionRefusal $refusal) {
            throw $refusal->under('namespace');
        }

        $required = $namespace;
        if ($project !== $authored) {
            try {
                $required = self::authoredNamespace($project);
            } catch (RuleOptionRefusal $refusal) {
                throw $refusal->under('namespace')->inProject();
            }
        }
        return new self(
            new ClassEfferentOptions(self::isLevelOn($config, 'class', $class), $class->warning, $class->error),
            new NamespaceEfferentOptions($config->boolean('enabled', true) && $namespace->enabled, $namespace->warning, $namespace->error, $namespace->limits),
            NamespaceObligations::resolve($config->producer, self::AUDIT, $required, $namespace),
        );
    }

    private static function authoredNamespace(ResolvedRuleOptionValues $config): NamespaceEfferentOptions
    {
        $level = NamespaceEfferentOptions::fromResolved($config->atLevel('namespace'));
        $band = new NamespaceEfferentOptions(self::isLevelOn($config, 'namespace', $level), $level->warning, $level->error, $level->limits);
        $band->validateSelection($config);
        return $band;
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
