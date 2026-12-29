<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use Qualimetrix\Core\Symbol\SymbolLevel;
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
    private readonly bool $hasFiles;

    /**
     * @param Closure(int):void $checkpoint
     * @param array{declarationLines:array<string,int>, measuredFiles:array<string,true>} $roster
     * @param array<string,string> $names
     */
    public function __construct(private readonly Closure $checkpoint, array $roster, array $names)
    {
        $this->subjects = new MeasurementSubjects($checkpoint, $roster, $names);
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

    public function mode(mixed $mode, mixed $reason): void
    {
        $this->summary->check($mode, $reason);
        $this->measured = $mode === 'full';
    }

    /** @param list<mixed> $metadata */
    public function define(int $id, string $level, string $key, array $metadata): void
    {
        $target = self::definitionTarget($level, $key, $metadata);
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
    private static function definitionTarget(string $level, string $key, array $metadata): string
    {
        if (SymbolLevel::tryFrom($level) === null || $key === '' || str_contains($key, ':')
            || \count($metadata) !== 4 || !self::origin($level, $key, $metadata)
            || !MeasurementQuality::definition($level, $key, $metadata)) {
            throw new UnexpectedValueException('Invalid metric definition.');
        }
        [$storage, $origin] = $metadata;

        return self::target($level, $storage, $origin);
    }

    private static function target(string $level, mixed $storage, mixed $origin): string
    {
        $target = $storage === 'logical' ? 'logical' : $level;
        $scope = match ($target) {
            'logical' => $level === 'class' && $origin === 'measured' ? 'logical' : false,
            'class', 'callable' => 'declaration',
            default => 'aggregate',
        };
        if ($scope === false || $storage !== $scope) {
            throw new UnexpectedValueException('Invalid metric scope.');
        }

        return $target;
    }

    /** @param list<mixed> $metadata */
    private static function origin(string $level, string $key, array $metadata): bool
    {
        [, $origin, $source, $detail] = $metadata;
        if ($origin === 'measured') {
            return [$source, $detail] === [null, null];
        }
        if (!\is_string($source) || !\is_string($detail) || \in_array('', [$source, $detail], true)) {
            return false;
        }
        if ($origin === 'aggregation') {
            return $key === $source . '.' . $detail;
        }

        return \in_array($origin, ['builtin', 'configured'], true) && self::formulaSource($level, $source);
    }

    private static function formulaSource(string $level, string $source): bool
    {
        return match ($level) {
            'class', 'namespace' => $source === $level,
            'project' => \in_array($source, ['project', 'namespace'], true),
            default => false,
        };
    }

    /** @param list<mixed> $metadata */
    public function subject(int $id, string $canonical, string $kind, ?int $logical, array $metadata): void
    {
        $this->quality->finishSubject();
        $this->subjects->accept($id, $canonical, $kind, $logical, $metadata);
        $this->current = match ($kind) {
            'function', 'method' => 'callable',
            default => $kind,
        };
        $this->absences->subject($this->current, $canonical);
    }

    public function value(int $definition, int|float $value, int $quality): void
    {
        if (!$this->measured || ($this->levels[$definition] ?? null) !== $this->current) {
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

    public function finish(): void
    {
        $this->quality->finishSubject();
        $this->subjects->finish();
        $this->absences->finish();
    }
}
