<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;

use Generator;

use IteratorAggregate;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementRoster;
use Throwable;
use UnexpectedValueException;

/**
 * Owner codecs borrow a contiguous section; no section is buffered or revisited.
 *
 * @phpstan-import-type Projection from RosterRecords as Roster
 */
final readonly class RecordCursor
{
    // A doubled packed table needs 32 bytes per entry, a keyed table up to
    // 80. The roster reconciles regular targets, links, names and terminals;
    // installation joins answers with source paths. Graph and view codecs
    // have nested populations and check their individual tables instead.
    private const array TABLE_BYTES = [
        'sources' => 32, 'scope' => 32, 'schedule' => 32,
        'roster' => 4 * 80, 'install' => 2 * 80,
    ];

    /** @var Generator<int, list<mixed>, void, Publication> */
    private Generator $rows;
    /** @var Closure(int): void */
    public Closure $checkpoint;

    /** @param array<string,string>|null $expected */
    public function __construct(ImageSessionInterface $session, ?array $expected = null, bool $isRosterOnly = false)
    {
        $this->checkpoint = $session->checkpoint(...);
        $this->rows = self::image($session, $expected, $isRosterOnly);
    }

    /**
     * @param array<string,string>|null $expected
     *
     * @return Generator<int, list<mixed>, void, Publication>
     */
    private static function image(ImageSessionInterface $session, ?array $expected, bool $isRosterOnly): Generator
    {
        [$flat, $nested] = $isRosterOnly
            ? [['sources', 'scope'], ['roster']]
            : [['sources', 'scope', 'schedule'], ['roster', 'install', 'graph', 'views']];
        foreach ($flat as $name) {
            yield ['section', $name];
            yield from self::tuples($session, $name, $expected);
        }
        foreach ($nested as $name) {
            yield ['section', $name];
            $section = self::tuples($session, $name, $expected);
            foreach ($section as $tuple) {
                try {
                    yield [$name, $tuple];
                } catch (Throwable $failure) {
                    self::abort($section, $failure);
                }
            }
        }

        return Publication::read($session->terminal(), null);
    }

    /**
     * @param array<string,string>|null $expected
     *
     * @return iterable<list<mixed>>
     */
    public static function tuples(ImageSessionInterface $session, string $name, ?array $expected = null): iterable
    {
        $digest = $expected === null ? null : hash_init('sha256');
        $rows = self::cursor($session, $name);
        foreach ($rows as $row) {
            try {
                $tuple = RecordLine::decode($row);
                if ($digest !== null) {
                    hash_update($digest, serialize($tuple));
                }
                yield $tuple;
            } catch (Throwable $failure) {
                self::abort($rows, $failure);
            }
        }
        if ($digest !== null && hash_final($digest, true) !== ($expected[$name] ?? null)) {
            throw new UnexpectedValueException('Snapshot image differs from the accepted transfer.');
        }
    }

    /** @return iterable<string> */
    private static function cursor(ImageSessionInterface $session, string $name): iterable
    {
        $section = $session->records($name);
        $rows = $section instanceof IteratorAggregate ? $section->getIterator() : $section;

        return isset(self::TABLE_BYTES[$name]) ? self::boundedRows($session, $rows, self::TABLE_BYTES[$name]) : $rows;
    }

    /**
     * @template T
     *
     * @param iterable<T> $rows
     * @param Closure(T):void $accept
     */
    public static function consume(iterable $rows, Closure $accept): void
    {
        $iterator = $rows instanceof IteratorAggregate ? $rows->getIterator() : $rows;
        try {
            foreach ($iterator as $row) {
                $accept($row);
            }
        } catch (Throwable $failure) {
            self::abort($iterator, $failure);
        }
    }

    /**
     * @param iterable<string> $rows
     * @param Closure(list<mixed>,int):void $accept
     */
    public static function lines(iterable $rows, Closure $accept): void
    {
        self::consume($rows, static function (string $line) use ($accept): void {
            $accept(RecordLine::decode($line), \strlen($line));
        });
    }

    /**
     * @param iterable<array{int,string,string,string}> $rows
     * @param Closure(array{int,string,string,list<mixed>}):void $accept
     */
    public static function definitions(iterable $rows, Closure $accept): void
    {
        self::consume($rows, static function ($row) use ($accept): void {
            $accept([$row[0], $row[1], $row[2], RecordLine::decode($row[3])]);
        });
    }

    /**
     * @param iterable<array{int,string,string,?int,string}> $rows
     * @param Closure(array{int,string,string,?int,list<mixed>}):void $accept
     */
    public static function subjects(iterable $rows, Closure $accept): void
    {
        self::consume($rows, static function ($row) use ($accept): void {
            $accept([$row[0], $row[1], $row[2], $row[3], RecordLine::decode($row[4])]);
        });
    }

    public function fail(Throwable $failure): never
    {
        self::abort($this->rows, $failure);
    }

    /** @param iterable<mixed> $rows */
    private static function abort(iterable $rows, Throwable $failure): never
    {
        // A retained decoder trace can keep the physical cursor suspended.
        if ($rows instanceof Generator) {
            try {
                $rows->throw($failure);
            } catch (Throwable) {
                throw $failure;
            }
        }
        throw $failure;
    }

    /**
     * Bound flat tables by rows already read, never an advertised count.
     * Keep the allowance through the final consistency checks.
     *
     * @param iterable<string> $rows
     *
     * @return iterable<string>
     */
    private static function boundedRows(ImageSessionInterface $session, iterable $rows, int $width): iterable
    {
        $count = 0;
        foreach ($rows as $row) {
            try {
                $session->checkpoint(++$count * $width);
                yield $row;
            } catch (Throwable $failure) {
                self::abort($rows, $failure);
            }
        }
        $session->checkpoint($count * $width);
    }

    public function at(string $tag): bool
    {
        return ($this->rows->current()[0] ?? null) === $tag;
    }

    /** Decoded records stay live after the iterator reaches its terminal. */
    public function checkMemory(int $bytes = 0): void
    {
        ($this->checkpoint)($bytes);
    }

    /** @return list<mixed> */
    public function take(string $tag, int $width): array
    {
        $row = $this->rows->current();
        if ($row === null || \count($row) !== $width || $row[0] !== $tag) {
            throw new UnexpectedValueException('Missing or malformed snapshot record.');
        }
        $this->rows->next();

        return $row;
    }

    /** @return list<mixed> */
    public function tuple(string $tag): array
    {
        $tuple = $this->take($tag, 2)[1];
        if (!\is_array($tuple) || !array_is_list($tuple)) {
            throw new UnexpectedValueException('Expected a snapshot tuple.');
        }

        return $tuple;
    }

    public function enter(string $tag): void
    {
        if ($this->take('section', 2)[1] !== $tag) {
            throw new UnexpectedValueException('Unexpected snapshot section.');
        }
    }

    /** @return iterable<list<mixed>> */
    public function section(string $tag): iterable
    {
        $this->enter($tag);
        while ($this->at($tag)) {
            yield $this->tuple($tag);
        }
    }

    /** @return list<SourceOutcome> */
    public function sources(int $maxEntries): array
    {
        $this->enter('sources');

        return MeasurementRoster::sources($this->take('sources', 2)[1], $maxEntries, fn() => $this->tuple('source'));
    }

    /**
     * @param list<SourceOutcome> $sources
     * @param list<mixed> $scope
     *
     * @return Roster
     */
    public function roster(InstallLimits $limits, array $sources, array $scope): array
    {
        return MeasurementRoster::decode($this->section('roster'), $sources, $scope, $limits->maxEntries, $limits->maxBytes, $this->checkMemory(...));
    }

    public function publication(): Publication
    {
        if ($this->rows->valid()) {
            throw new UnexpectedValueException('Unexpected snapshot records after the last section.');
        }

        return $this->rows->getReturn();
    }
}
