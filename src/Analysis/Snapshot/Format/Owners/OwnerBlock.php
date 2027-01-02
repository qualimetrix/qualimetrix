<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use UnexpectedValueException;

/** @phpstan-import-type Projection from OwnerReader */
final class OwnerBlock
{
    private bool $provisional;
    private int $layerCount;
    private readonly int $codesStart;
    /** @var list<string> */
    private array $layers = [];
    /** @var array<string,true> */
    private array $seen = [];
    /** @var array<string,string|bool> */
    private array $owners = [];
    private string $source;
    private string $target;
    private readonly CycleMarks $marks;

    /**
     * @param list<string> $names
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        private readonly string $view,
        private readonly array $names,
        int $count,
        private readonly Closure $checkpoint,
    ) {
        $this->codesStart = $count - (int) ceil(\count($names) / OwnerIndex::CHUNK);
        $this->marks = new CycleMarks();
    }

    /** @param list<mixed> $row */
    public function accept(array $row, int $position): void
    {
        if ($position === 0) {
            $this->header($row);
        } elseif ($position <= $this->layerCount) {
            $this->layer($row, $position);
        } elseif ($position < $this->codesStart) {
            $this->mark($row, $position - $this->layerCount - 1);
        } else {
            $this->codes($row);
        }
    }

    /** @param list<mixed> $row */
    private function header(array $row): void
    {
        if (\count($row) !== 4 || $row[0] !== 'view' || $row[1] !== $this->view || !\is_bool($row[2])
            || !\is_int($row[3]) || $row[3] < 0 || $row[3] >= $this->codesStart || ($this->codesStart - 1 - $row[3]) % 3 !== 0) {
            throw new UnexpectedValueException('Invalid owner block header.');
        }
        $this->provisional = $row[2];
        $this->layerCount = $row[3];
    }

    /** @param list<mixed> $row */
    private function layer(array $row, int $position): void
    {
        if (\count($row) !== 3 || $row[0] !== 'layer' || $row[1] !== $position + 1
            || !\is_string($row[2]) || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $row[2]) !== 1 || isset($this->seen[$row[2]])) {
            throw new UnexpectedValueException('Invalid owner dictionary.');
        }
        ($this->checkpoint)(2048 + 112 * $position);
        $this->layers[] = $row[2];
        $this->seen[$row[2]] = true;
    }

    /** @param list<mixed> $row */
    private function mark(array $row, int $position): void
    {
        $tag = ['from', 'to', 'relations'][$position % 3];
        if (\count($row) !== 2 || $row[0] !== $tag) {
            throw new UnexpectedValueException('Invalid owner mark.');
        }
        if ($tag === 'relations') {
            self::relations($row[1]);
            ($this->checkpoint)(4096 + 80 * $position);
            $this->marks->add($this->source, $this->target, $row[1]);
        } elseif (!\is_string($row[1]) || !self::exactEndpoint($row[1])) {
            throw new UnexpectedValueException('Invalid marked endpoint.');
        } elseif ($tag === 'from') {
            $this->source = $row[1];
        } else {
            $this->target = $row[1];
        }
    }

    private static function exactEndpoint(string $name): bool
    {
        // A missing instance has only been checked as an exact selector against a template.
        return preg_match('/\A[A-Za-z]/', $name) === 1 && strpbrk($name, '*?') === false
            && strpbrk(str_replace(['\\\\', '\\{', '\\}', '\\['], '', $name), '{}[') === false;
    }

    /** @phpstan-assert list<string>|null $relations */
    private static function relations(mixed $relations): void
    {
        if ($relations === null) {
            return;
        }
        if (!\is_array($relations) || $relations === [] || \count($relations) > \count(DependencyType::cases())) {
            throw new UnexpectedValueException('Invalid mark relations.');
        }
        $seen = [];
        foreach ($relations as $kind) {
            if (!\is_string($kind) || DependencyType::tryFrom($kind) === null || isset($seen[$kind])) {
                throw new UnexpectedValueException('Invalid mark relation.');
            }
            $seen[$kind] = true;
        }
    }

    /** @param list<mixed> $row */
    private function codes(array $row): void
    {
        $offset = \count($this->owners);
        $length = min(OwnerIndex::CHUNK, \count($this->names) - $offset);
        if (\count($row) !== 3 || $row[0] !== 'codes' || $row[1] !== $offset || !\is_string($row[2]) || $length < 1) {
            throw new UnexpectedValueException('Invalid owner chunk.');
        }
        ($this->checkpoint)(131072 + 32 * $length + 80 * ($offset + $length));
        $bytes = base64_decode($row[2], true);
        if ($bytes === false || \strlen($bytes) !== 4 * $length || base64_encode($bytes) !== $row[2]) {
            throw new UnexpectedValueException('Invalid packed owners.');
        }
        $codes = unpack('N*', $bytes);
        \assert($codes !== false);
        foreach ($codes as $code) {
            $this->owners[$this->names[$offset++]] = match ($code) {
                0 => false,
                1 => true,
                default => $this->layers[$code - 2] ?? throw new UnexpectedValueException('Unknown owner code.'),
            };
        }
    }

    /** @return Projection */
    public function projection(): array
    {
        if (\count($this->owners) !== \count($this->names)) {
            throw new UnexpectedValueException('Incomplete owner block.');
        }

        return [
            'owners' => $this->owners,
            'observedNames' => $this->names,
            'provisional' => $this->provisional,
            'marks' => $this->marks->allows(...),
        ];
    }
}
