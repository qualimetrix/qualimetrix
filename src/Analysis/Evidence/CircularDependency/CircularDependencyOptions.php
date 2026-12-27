<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency;

use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\CycleEdgeFilter;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\SymbolLevel;

final readonly class CircularDependencyOptions implements LevelGatedOptionsInterface
{
    /**
     * The kinds `ignore-relations` names, aliases expanded, each once, in the
     * order first named.
     *
     * @var list<DependencyType>
     */
    public array $ignoredRelations;

    /**
     * @param bool $enabled Whether the rule is enabled
     * @param int $maxCycleSize Maximum cycle size to report (0 = report all)
     * @param bool $directAsError Treat direct cycles (A→B→A) as errors
     * @param list<DependencyType> $ignoredRelations Dependency kinds whose records do not form cycles
     * @param bool $reportEdges Report individual dependency sites inside cycles
     */
    public function __construct(
        public bool $enabled = true,
        public int $maxCycleSize = 0,
        public bool $directAsError = true,
        array $ignoredRelations = [],
        public bool $reportEdges = true,
    ) {
        $unique = [];
        foreach ($ignoredRelations as $kind) {
            $unique[$kind->value] ??= $kind;
        }
        $this->ignoredRelations = array_values($unique);
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self(
            enabled: $config->boolean('enabled', true),
            maxCycleSize: $config->integer('max-cycle-size', 0),
            directAsError: $config->boolean('direct-as-error', true),
            ignoredRelations: CycleEdgeFilter::expandRelations($config->strings('ignore-relations')),
            reportEdges: $config->boolean('report-edges', true),
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function levelSwitch(SymbolLevel $level): ?array
    {
        return $level === SymbolLevel::Class_ ? ['key' => 'report-edges', 'enabled' => $this->reportEdges] : null;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        if (!$this->enabled) {
            return null;
        }

        return (int) $value <= 2 && $this->directAsError ? Severity::Error : Severity::Warning;
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'direct-as-error' => RuleOptionShape::boolean()->orNull(),
            'ignore-relations' => CycleEdgeFilter::optionShape(),
            'max-cycle-size' => RuleOptionShape::integer()->orNull(),
            'report-edges' => RuleOptionShape::boolean()->orNull(),
        ]);
    }
}
