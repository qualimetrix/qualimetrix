<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Reconcile the actual selection, gate and comparison with independently counted declarations. */
final class NamespaceMeasurements
{
    /** @var array<string, string> */
    private array $outcomes = [];

    private function __construct(private readonly string $producer, private readonly string $key) {}

    public static function start(AnalysisContext $context, string $producer): ?self
    {
        foreach ([NamespaceObligations::MEASUREMENT, NamespaceObligations::LOCAL_MEASUREMENT] as $key) {
            if ($context->expectsPolicy($producer, $key)) {
                return new self($producer, $key);
            }
        }
        return null;
    }

    public function outside(SymbolPath $path): void
    {
        $this->record($path, 'outside');
    }

    public function gated(SymbolPath $path): void
    {
        $this->record($path, 'gated');
    }

    public function compared(SymbolPath $path): void
    {
        $this->record($path, 'compared');
    }

    private function record(SymbolPath $path, string $state): void
    {
        $name = $path->namespace ?? '';
        $this->outcomes[$name] = isset($this->outcomes[$name]) ? 'duplicate' : $state;
    }

    public function finish(AnalysisContext $context, NamespaceBand $band): void
    {
        $roster = new NamespaceRoster($context->metrics, $context->dependencyGraph);
        if ($context->projectScope->projectSourcesChanged()) {
            $observed = array_count_values(array_intersect_key($this->outcomes, $roster->counts));
            $context->recordPolicy($this->producer, $this->key, skipped: 'Invocation changed the project source set.', outside: $observed['outside'] ?? 0);
            return;
        }
        $reasons = self::gaps($context, $roster);
        $outside = 0;
        $minimum = $band->decisionBand()->minClassCount;
        foreach ($roster->counts as $name => $counts) {
            $outcome = $this->outcomes[$name] ?? null;
            if ($outcome === 'outside') {
                ++$outside;
                continue;
            }
            if ($outcome === null && !$band->limits->selects($name)) {
                ++$outside;
                continue;
            }
            $reason = self::failure($context, $name, $counts, $minimum, $outcome);
            if ($reason !== null) {
                $reasons[] = $name . ': ' . $reason;
            }
        }
        $context->recordPolicy($this->producer, $this->key, $reasons, outside: $outside);
    }

    /** @return list<string> */
    private static function gaps(AnalysisContext $context, NamespaceRoster $roster): array
    {
        $reasons = [];
        if (!$context->collectionComplete) {
            $reasons[] = 'Collection was incomplete. Fix the reported parse or file access errors and rerun.';
        }
        if (!$context->projectScope->judgesProjectMeasurement()) {
            array_push($reasons, ...self::sourceGaps($context));
        }
        if ($context->namespaceTree === null || !$roster->complete) {
            $reasons[] = 'The declaration and dependency inventories could not be reconciled.';
        }
        return $reasons;
    }

    /** @return non-empty-list<string> */
    private static function sourceGaps(AnalysisContext $context): array
    {
        $scope = $context->projectScope;
        $reasons = array_map(static fn($door): string => $door->measurementGap(), $scope->withheldBy());
        if (($scope->namespaceHeads['declared'] ?? null) === false) {
            $reasons[] = 'No PSR-4 map was found. Declare the project namespace roots in composer.json.';
        }
        if ($reasons !== []) {
            return $reasons;
        }

        return [$scope->judgesProjectAbsence()
            ? 'Removed PHP may affect dependencies. Check exclude for sources outside Composer roots.'
            : 'Verify that paths reach every Composer root and that the selected PSR-4 map includes a readable directory.'];
    }

    /** @param array{types: int, classes: int} $counts */
    private static function failure(AnalysisContext $context, string $name, array $counts, ?int $minimum, ?string $outcome): ?string
    {
        if (\in_array($outcome, [null, 'duplicate'], true)) {
            return 'Expected exactly one aggregate observation.';
        }
        $metrics = $context->metrics->get(SymbolPath::forNamespace($name));
        $classes = $metrics->get(MetricName::SIZE_CLASS_COUNT) ?? 0;
        if ($classes !== $counts['classes']) {
            return 'Own class count does not match declarations.';
        }
        if ($minimum === null && $classes + self::otherTypes($metrics) !== $counts['types']) {
            return 'Own type count does not match declarations.';
        }
        $expected = $classes < ($minimum ?? 0) ? 'gated' : 'compared';
        return $outcome === $expected ? null : "Expected $expected, observed $outcome.";
    }

    private static function otherTypes(MetricBag $metrics): int|float
    {
        return ($metrics->get(MetricName::SIZE_INTERFACE_COUNT) ?? 0)
            + ($metrics->get(MetricName::SIZE_TRAIT_COUNT) ?? 0) + ($metrics->get(MetricName::SIZE_ENUM_COUNT) ?? 0);
    }
}
