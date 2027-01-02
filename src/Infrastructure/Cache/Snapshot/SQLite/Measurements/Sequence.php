<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements;

final class Sequence
{
    private int $definition = 0;
    private int $subject = 0;
    private int $lastSubject = 0;
    private int $lastDefinition = 0;

    /** @return array{int,string,string,string}|array{int,string,string,?int,string}|array{int,int,int,int|float|null,?string,int}|null */
    public function accept(Relation $relation, mixed $row): ?array
    {
        if (!\is_array($row) || !array_is_list($row)) {
            return null;
        }

        return match ($relation) {
            Relation::Definitions => $this->definition($row),
            Relation::Subjects => $this->subject($row),
            Relation::Values => $this->value($row),
        };
    }

    /**
     * @param list<mixed> $row
     *
     * @return array{int,string,string,string}|null
     */
    private function definition(array $row): ?array
    {
        if (\count($row) !== 4 || $row[0] !== ++$this->definition
            || !self::bytes($row[1]) || !self::bytes($row[2]) || !self::bytes($row[3])) {
            return null;
        }

        return [$this->definition, $row[1], $row[2], $row[3]];
    }

    /**
     * @param array<int,mixed> $row
     *
     * @return array{int,string,string,?int,string}|null
     */
    public function subject(array $row, bool $sparse = false): ?array
    {
        if (\count($row) !== 5 || !array_is_list($row) || !\is_int($row[0]) || $row[0] <= $this->subject
            || (!$sparse && $row[0] !== $this->subject + 1)
            || !self::bytes($row[1]) || !self::bytes($row[2]) || !self::bytes($row[4])) {
            return null;
        }
        $this->subject = $row[0];
        $logical = $row[3];
        if ($logical !== null && !$this->earlier($logical)) {
            return null;
        }

        return [$this->subject, $row[1], $row[2], $logical, $row[4]];
    }

    /** @phpstan-assert-if-true int $logical */
    private function earlier(mixed $logical): bool
    {
        return \is_int($logical) && $logical >= 1 && $logical < $this->subject;
    }

    /** @phpstan-assert-if-true string $value */
    private static function bytes(mixed $value): bool
    {
        return \is_string($value) && \strlen($value) <= 65_536;
    }

    /**
     * @param array<int,mixed> $row
     *
     * @return array{int,int,int,int|float|null,?string,int}|null
     */
    public function value(array $row, ?ValueLookup $lookup = null, ?int $id = null): ?array
    {
        if (\count($row) !== 6 || !array_is_list($row)) {
            return null;
        }
        [$subject, $definition, $type, $number, $bits, $quality] = $row;
        if (!$this->acceptsKey($subject, $definition, $lookup, $id)) {
            return null;
        }
        if (!\is_int($quality) || $quality < 0 || $quality > 3) {
            return null;
        }

        $scalar = Scalar::decode($type, $number, $bits);

        return $scalar === null ? null : [$subject, $definition, ...$scalar, $quality];
    }

    /**
     * @phpstan-assert-if-true positive-int $subject
     * @phpstan-assert-if-true positive-int $definition
     */
    private function acceptsKey(mixed $subject, mixed $definition, ?ValueLookup $lookup, ?int $id): bool
    {
        if (!\is_int($subject) || !\is_int($definition) || $subject < 1 || $definition < 1) {
            return false;
        }
        if ($lookup === ValueLookup::Definition) {
            // Ranking order can revisit smaller subject IDs. Lookup reconciles the population by ID.
            return $definition === $id;
        }

        return ($lookup === null || $subject === $id) && $this->advance($subject, $definition);
    }

    private function advance(int $subject, int $definition): bool
    {
        if ($subject < $this->lastSubject
            || ($subject === $this->lastSubject && $definition <= $this->lastDefinition)) {
            return false;
        }
        $this->lastSubject = $subject;
        $this->lastDefinition = $definition;

        return true;
    }
}
