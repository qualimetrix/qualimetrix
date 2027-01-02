<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Closure;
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
    private readonly MarkRecords $directions;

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
        $this->directions = new MarkRecords();
    }

    /** @param list<mixed> $row */
    public function accept(array $row, int $position): void
    {
        if ($position === 0) {
            $this->header($row);
        } elseif ($position <= $this->layerCount) {
            $this->layer($row, $position);
        } elseif ($position < $this->codesStart) {
            ($this->checkpoint)(4096 + 80 * $position);
            $this->directions->accept($row, $position - $this->layerCount - 1);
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
    private function codes(array $row): void
    {
        $offset = \count($this->owners);
        $length = min(OwnerIndex::CHUNK, \count($this->names) - $offset);
        if (\count($row) !== 3 || $row[0] !== 'codes' || $row[1] !== $offset || !\is_string($row[2]) || $length < 1) {
            throw new UnexpectedValueException('Invalid owner chunk.');
        }
        ($this->checkpoint)(131072 + 32 * $length + 80 * ($offset + $length));
        foreach (self::unpack($row[2], $length) as $code) {
            $this->owners[$this->names[$offset++]] = $this->resolve($code);
        }
    }

    private function resolve(int $code): string|bool
    {
        return match ($code) {
            0 => false,
            1 => true,
            default => $this->layers[$code - 2] ?? throw new UnexpectedValueException('Unknown owner code.'),
        };
    }

    /** @return array<int,int> */
    private static function unpack(string $encoded, int $length): array
    {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || \strlen($bytes) !== 4 * $length || base64_encode($bytes) !== $encoded) {
            throw new UnexpectedValueException('Invalid packed owners.');
        }
        $codes = unpack('N*', $bytes);
        \assert($codes !== false);

        return $codes;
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
            'marks' => $this->directions->marks->allows(...),
        ];
    }
}
