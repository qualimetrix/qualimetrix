<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use UnexpectedValueException;

final class MeasurementCatalog
{
    /** @var array<int, ?string> Null when a definition cannot have values in this run. */
    private array $levels = [];
    /** @var array<int, string> */
    private array $keys = [];
    private string $current;
    private bool $measured;
    private readonly MeasurementSubjects $subjects;
    private readonly MeasurementSummary $summary;
    private readonly MeasurementQuality $quality;
    private readonly MeasurementAbsences $absences;
    private ?MeasurementAggregates $aggregates = null;
    private readonly bool $hasFiles;
    private int $remainingValues = \PHP_INT_MAX;

    /**
     * @param Closure(int):void $checkpoint
     * @param array{declarationLines:array<string,int>, measuredFiles:array<string,true>} $roster
     * @param array<string,string>|null $names
     * @param array<string,string>|null $canonicalByFold
     */
    public function __construct(private readonly Closure $checkpoint, private readonly array $roster, ?array $names, ?array $canonicalByFold = null)
    {
        $this->subjects = new MeasurementSubjects($checkpoint, $roster, $names, $canonicalByFold);
        $this->hasFiles = $roster['measuredFiles'] !== [];
        $this->absences = new MeasurementAbsences($checkpoint);
        $this->summary = new MeasurementSummary($this->absences);
        $this->quality = new MeasurementQuality();
    }

    /** @param list<mixed> $row */
    public function summary(array $row): void
    {
        $this->summary->accept($row);
    }

    public function mode(mixed $mode, mixed $reason, int $valueCount = \PHP_INT_MAX): void
    {
        $this->summary->check($mode, $reason);
        $this->remainingValues = $valueCount;
        $this->measured = $mode === 'full';
        if ($this->measured && $this->hasFiles) {
            $this->aggregates = new MeasurementAggregates($this->checkpoint);
        }
    }

    /** @param list<mixed> $metadata */
    public function define(int $id, string $level, string $key, array $metadata): void
    {
        $target = MeasurementDefinition::target($level, $key, $metadata);
        if (!$this->hasFiles && \in_array($metadata[1], ['configured', 'builtin'], true)) {
            $target = null;
        } elseif ($metadata[1] === 'configured' && $this->measured) {
            $this->absences->configured($id, $level, $key);
        }
        if (($id & ($id - 1)) === 0) {
            ($this->checkpoint)(128 * $id);
        }
        $this->levels[$id] = $target;
        $this->keys[$id] = $key;
    }

    /** @param list<mixed> $metadata */
    public function subject(int $id, string $canonical, string $kind, ?int $logical, array $metadata): void
    {
        $this->quality->finishSubject();
        $this->subjects->accept($id, $canonical, $kind, $logical, $metadata, $this->aggregates);
        $this->current = match ($kind) {
            'function', 'method' => 'callable',
            default => $kind,
        };
        $this->absences->subject($this->current, $canonical);
    }

    public function value(int $definition, int|float $value, int $quality): void
    {
        if (!$this->measured || ($this->levels[$definition] ?? null) !== $this->current || $this->remainingValues-- <= 0) {
            throw new UnexpectedValueException('Metric outside its declared scope.');
        }
        $this->absences->value($definition, $this->keys[$definition]);
        if (!$this->quality($this->keys[$definition], $value, $quality)) {
            throw new UnexpectedValueException('Invalid measurement quality.');
        }
    }

    private function quality(string $key, int|float $value, int $quality): bool
    {
        return match ($key) {
            MeasurementRecords::DEPTH => $this->quality->depth($value, $quality),
            MeasurementRecords::UNRESOLVED => $this->quality->unresolved($value, $quality),
            MeasurementRecords::PATHS => MeasurementQuality::paths($value, $quality),
            default => $quality === 0,
        };
    }

    public function overlay(): void
    {
        $this->quality->finishSubject();
        $this->current = 'logical';
    }

    public function finishLookup(?int $definition): void
    {
        $this->finishPopulation();
        $this->absences->checkGroups();
        if ($definition !== null) {
            $this->absences->reconcile($definition);
        }
    }

    public function finishClassLookup(?int $definition): void
    {
        $this->quality->finishSubject();
        $this->subjects->finishClasses($definition === null ? 1 : \count($this->roster['declarationLines']));
        $this->absences->checkClasses($definition === null ? $this->roster['declarationLines'] : []);
        if ($definition !== null) {
            $this->absences->reconcile($definition);
        }
    }

    public function finish(): void
    {
        $this->finishPopulation();
        $this->absences->finish();
    }

    private function finishPopulation(): void
    {
        $this->quality->finishSubject();
        $this->subjects->finish();
        if ($this->measured && !$this->hasFiles && isset($this->current)) {
            throw new UnexpectedValueException('Unexpected metric subject without measured files.');
        }
        $this->aggregates?->finish();
    }
}
