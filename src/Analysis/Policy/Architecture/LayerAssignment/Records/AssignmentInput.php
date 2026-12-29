<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Closure;
use Generator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Throwable;
use UnexpectedValueException;

/** One forward pass; counts never drive allocation ahead of the actual rows. */
final class AssignmentInput
{
    public private(set) int $position = 0;
    /** @var Generator<mixed,mixed> */
    private Generator $rows;
    private bool $started = false;
    private readonly MembershipWork $membership;

    /**
     * @param iterable<mixed> $records
     * @param (Closure(list<mixed>):void)|null $candidate
     */
    public function __construct(iterable $records, public readonly AssignmentWork $work, private readonly ?Closure $candidate = null, public readonly bool $stored = false)
    {
        $this->rows = $records instanceof Generator ? $records : (static function () use ($records): Generator {
            yield from $records;
        })();
        $this->membership = new MembershipWork($work);
    }

    public static function same(mixed $actual, mixed $expected): void
    {
        if ($actual !== $expected) {
            throw new UnexpectedValueException('Invalid assignment evidence.');
        }
    }

    /** @param array<array-key,mixed> $index */
    public static function fresh(array $index, string $key): void
    {
        self::same(isset($index[$key]), false);
    }

    public function finish(): void
    {
        self::same($this->rows->valid(), false);
    }

    /** A retained exception trace can otherwise keep the inner cursor suspended. */
    public function abort(Throwable $failure): never
    {
        if ($this->started && $this->rows->valid()) {
            try {
                $this->rows->throw($failure);
            } catch (Throwable) {
                // Cleanup must preserve the original decoding failure.
                throw $failure;
            }
        }
        throw $failure;
    }

    public function skip(int $prefix): void
    {
        while ($this->position < $prefix) {
            $this->started = true;
            $row = $this->rows->current();
            if (!\is_array($row) || !array_is_list($row)) {
                throw new UnexpectedValueException('Missing assignment metadata.');
            }
            $this->consume($row);
        }
    }

    public function at(string $tag): bool
    {
        $row = $this->rows->current();

        return \is_array($row) && ($row[0] ?? null) === $tag;
    }

    public function atCriterion(string $kind): bool
    {
        return $this->at('criterion') && ($this->rows->current()[1] ?? null) === $kind;
    }

    /** After metadata, only flat assignment tuples of at most four fields remain. */
    public function consumeAnswers(): void
    {
        while ($this->rows->valid()) {
            $row = $this->rows->current();
            if (!\is_array($row) || \count($row) > 4 || !array_is_list($row)) {
                throw new UnexpectedValueException('Invalid assignment answer.');
            }
            $this->consume($row);
        }
    }

    public function compilation(string $pattern, int $passes = 1): void
    {
        $this->membership->compilation(\strlen($pattern), $passes);
        $this->work->checkMemory(12 * \strlen($pattern));
    }

    /** @return list<mixed> */
    public function read(string $tag, int $fields): array
    {
        $this->started = true;
        $row = $this->rows->current();
        if (!\is_array($row) || \count($row) !== $fields + 1 || !array_is_list($row) || $row[0] !== $tag) {
            throw new UnexpectedValueException('Invalid assignment record.');
        }
        $this->consume($row);

        return $row;
    }

    /** @param list<mixed> $row */
    private function consume(array $row): void
    {
        $this->work->record($row);
        $this->candidate?->__invoke($row);
        ++$this->position;
        $this->rows->next();
    }

    public function number(mixed $value): int
    {
        return \is_int($value) && $value >= 0 ? $value : throw new UnexpectedValueException('Invalid count.');
    }

    public function positive(mixed $value): int
    {
        return $this->number($value) > 0 ? $value : throw new UnexpectedValueException('Expected a positive count.');
    }

    /**
     * @param list<mixed> $counts
     *
     * @return list<list<string>>
     */
    public function lists(array $counts): array
    {
        return array_map($this->strings(...), $counts);
    }

    public function text(mixed $value): string
    {
        return \is_string($value) && $value !== '' ? $value : throw new UnexpectedValueException('Invalid assignment string.');
    }

    public function flag(mixed $value): bool
    {
        return \is_bool($value) ? $value : throw new UnexpectedValueException('Invalid assignment flag.');
    }

    /** @return list<string> */
    public function strings(mixed $count): array
    {
        $size = $this->number($count);
        $values = [];
        for ($i = 0; $i < $size; ++$i) {
            $value = $this->text($this->read('value', 1)[1]);
            $this->work->appending(\count($values));
            $values[] = $value;
        }

        return $values;
    }

    /** @param list<mixed> $expected */
    public function expect(array $expected): void
    {
        self::same($this->read($expected[0], \count($expected) - 1), $expected);
    }
}
