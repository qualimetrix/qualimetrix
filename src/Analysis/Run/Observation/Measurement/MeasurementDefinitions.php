<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Measurement;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassKeyScope;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\PublicMetric;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Assign a local ID once per effective key. Direct and aggregated publications
 * can share a name only when both definitions describe the same value.
 *
 * @phpstan-type Metadata array{string, string, ?string, ?string}
 */
final class MeasurementDefinitions
{
    /** @var list<array{int, string, string, Metadata}> */
    private array $rows = [];
    /** @var array<string, array<string, int>> */
    private array $ids = [];

    /**
     * @param list<MetricDefinition> $definitions
     * @param iterable<array{SymbolLevel, string, string, ?string, ?string}> $formulas
     */
    public function __construct(array $definitions, iterable $formulas)
    {
        foreach ($definitions as $definition) {
            $this->measured($definition);
        }
        foreach ($formulas as [$level, $name, $origin, $source, $text]) {
            $this->register($level, $name, [self::scope($level), $origin, $source, $text]);
        }
    }

    private function measured(MetricDefinition $definition): void
    {
        if ($definition->entryOnly) {
            return;
        }
        foreach ($definition->publicationLevels() as $level) {
            $scope = $level === SymbolLevel::Class_ && $definition->classKeyScope === ClassKeyScope::LogicalName
                ? 'logical' : self::scope($level);
            $this->register($level, $definition->name, [$scope, 'measured', null, null]);
        }
        $this->aggregates($definition);
    }

    private function aggregates(MetricDefinition $definition): void
    {
        foreach (SymbolLevel::cases() as $level) {
            foreach ($definition->publishedSuffixes($level) as $suffix) {
                $this->register($level, $definition->name . '.' . $suffix, [self::scope($level), 'aggregation', $definition->name, $suffix]);
            }
        }
    }

    private static function scope(SymbolLevel $level): string
    {
        return match ($level) {
            SymbolLevel::Class_, SymbolLevel::Callable => 'declaration',
            default => 'aggregate',
        };
    }

    /** @param Metadata $metadata */
    private function register(SymbolLevel $level, string $key, array $metadata): void
    {
        if (!PublicMetric::accepts($key)) {
            return;
        }
        $existing = $this->ids[$level->value][$key] ?? null;
        if ($existing !== null) {
            if ($this->rows[$existing - 1][3] !== $metadata) {
                throw new LogicException('Conflicting measurement definitions.');
            }

            return;
        }
        $id = \count($this->rows) + 1;
        $this->ids[$level->value][$key] = $id;
        $this->rows[] = [$id, $level->value, $key, $metadata];
    }

    /** @return iterable<array{int, string, string, Metadata}> */
    public function rows(): iterable
    {
        yield from $this->rows;
    }

    public function id(SymbolLevel $level, string $key, MetricSubject $subject): ?int
    {
        $id = $this->ids[$level->value][$key] ?? throw new LogicException('Undefined measurement: ' . $level->value . '/' . $key);
        $overlay = $this->rows[$id - 1][3][0] === 'logical';

        return ($subject->logicalClassPath() !== null) === $overlay ? $id : null;
    }
}
