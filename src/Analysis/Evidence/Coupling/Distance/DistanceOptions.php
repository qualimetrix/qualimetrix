<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Distance;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceThresholds;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\BandDirection;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionSurface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOptionQueries;
use Qualimetrix\Core\Pattern\NamespacePattern;

/**
 * Options for DistanceRule.
 *
 * Distance from main sequence: D = |A + I - 1|
 * Range: [0, 1]
 * - 0: on the main sequence
 * - 1: maximum distance
 *
 * Namespace filtering:
 * - By default, auto-detects project namespaces from composer.json (autoload.psr-4)
 * - Use `includeNamespaces` to override auto-detection with explicit list
 * - Use `suppress_namespaces` (universal per-rule option) to exclude specific namespaces
 * - External dependencies (not matching project namespaces) are always excluded
 */
final readonly class DistanceOptions extends NamespaceThresholds implements RuleOptionsInterface
{
    use ThresholdOptionQueries;

    /**
     * @param bool $enabled Enable distance rule
     * @param float $maxDistanceWarning Warning threshold for distance
     * @param float $maxDistanceError Error threshold for distance
     * @param list<NamespacePattern>|null $includeNamespaces Override auto-detected project namespaces (null = auto-detect from composer.json)
     * @param array{warning: string, error: string} $sources
     * @param int $minTypeCount Minimum number of own types in namespace for analysis (0 = disabled)
     */
    public function __construct(
        public bool $enabled = true,
        public float $maxDistanceWarning = 0.3,
        public float $maxDistanceError = 0.5,
        public ?array $includeNamespaces = null,
        public int $minTypeCount = 3,
        array $sources = ['warning' => 'default', 'error' => 'default'],
    ) {
        parent::__construct($sources);
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        $thresholds = ThresholdPair::fromResolved($config, RuleOptionSurface::bandFor(self::class, 'threshold'), 0.3, 0.5);
        return new self(
            enabled: $config->boolean('enabled', true),
            maxDistanceWarning: $thresholds->warning,
            maxDistanceError: $thresholds->error,
            includeNamespaces: DistanceNamespaces::read($config->list('include-namespaces')),
            minTypeCount: $config->integer('min-type-count', 3),
            sources: ['warning' => $config->writtenBy('max-distance-warning') ?? 'default', 'error' => $config->writtenBy('max-distance-error') ?? 'default'],
        );
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'max-distance-error' => RuleOptionShape::number()->orNull(),
            'max-distance-warning' => RuleOptionShape::number()->orNull(),
            'min-type-count' => RuleOptionShape::integer()->orNull(),
            'threshold' => RuleOptionShape::number()->orNull(),
        ])->alsoAcceptedAndValidatedByTheClass(
            'include-namespaces',
            DistanceNamespaces::shape(),
        )->band('threshold', 'max-distance-warning', 'max-distance-error', BandDirection::Rising);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            enabled: $this->enabled,
            maxDistanceWarning: $warning !== null ? (float) $warning : $this->maxDistanceWarning,
            maxDistanceError: $error !== null ? (float) $error : $this->maxDistanceError,
            includeNamespaces: $this->includeNamespaces,
            minTypeCount: $this->minTypeCount,
            sources: $this->overrideSources($warning, $error),
        );
    }

    protected function comparison(): array
    {
        return [
            'warning' => $this->maxDistanceWarning,
            'error' => $this->maxDistanceError,
            'minTypeCount' => $this->minTypeCount,
            'includeNamespaces' => array_map(static fn(NamespacePattern $pattern): string => $pattern->definition->display(), $this->includeNamespaces ?? []),
        ];
    }

    protected function thresholdPair(): ThresholdPair
    {
        return new ThresholdPair($this->maxDistanceWarning, $this->maxDistanceError);
    }

}
