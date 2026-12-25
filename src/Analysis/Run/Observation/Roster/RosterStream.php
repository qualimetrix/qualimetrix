<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Generator;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use UnexpectedValueException;

/** One flat row of lookahead. Charge strings before any path normalization. */
final class RosterStream
{
    /** @var Generator<mixed, mixed> */
    private readonly Generator $rows;
    private int $count = 0;

    /** @param iterable<mixed> $records */
    public function __construct(iterable $records, private readonly ObservationBudget $budget)
    {
        $this->rows = (static function () use ($records): Generator {
            yield from $records;
        })();
    }

    public function at(string $tag): bool
    {
        $row = $this->rows->current();

        return \is_array($row) && ($row[0] ?? null) === $tag;
    }

    /** @return list<mixed> */
    public function take(string $tag, int $width): array
    {
        $row = $this->rows->current();
        if (!\is_array($row) || \count($row) !== $width || !array_is_list($row)
            || $row[0] !== $tag || !$this->budget->row()) {
            throw new UnexpectedValueException('Invalid or over-budget roster row.');
        }
        foreach ($row as $value) {
            if (\is_string($value) && !$this->budget->reserve(0, \strlen($value))) {
                throw new UnexpectedValueException('Roster byte limit exceeded.');
            }
        }
        ++$this->count;
        $this->rows->next();

        return $row;
    }

    /** @return list<string> */
    public function paths(string $tag): array
    {
        $paths = [];
        while ($this->at($tag)) {
            $paths[] = self::relative($this->take($tag, 2)[1]);
        }

        return $paths;
    }

    public static function relative(string $path): string
    {
        if (str_contains($path, "\0") || RelativePath::fromString($path)->value() !== $path) {
            throw new UnexpectedValueException('Invalid published path.');
        }

        return $path;
    }

    public static function count(mixed $count): void
    {
        if (!\is_int($count) || $count < 0) {
            throw new UnexpectedValueException('Invalid count.');
        }
    }

    public static function entryKind(string $kind): string
    {
        if (!\in_array($kind, array_column(EntryKind::cases(), 'name'), true)) {
            throw new UnexpectedValueException('Invalid entry kind.');
        }

        return $kind;
    }

    /** @return array<string,string> */
    public function addresses(): array
    {
        $addresses = [];
        while ($this->at('address')) {
            [, $input, $address] = $this->take('address', 3);
            $input = self::absolute($input);
            if (isset($addresses[$input])) {
                throw new UnexpectedValueException('Duplicate address.');
            }
            $addresses[$input] = self::absolute($address);
        }

        return $addresses;
    }

    public static function absolute(string $path): string
    {
        if (str_contains($path, "\0") || AbsolutePath::fromString($path)->value() !== $path) {
            throw new UnexpectedValueException('Invalid physical path.');
        }

        return $path;
    }

    public function finish(): void
    {
        $count = $this->count;
        if ($this->take('end-roster', 2)[1] !== $count || $this->rows->valid()) {
            throw new UnexpectedValueException('Invalid roster extent.');
        }
    }
}
