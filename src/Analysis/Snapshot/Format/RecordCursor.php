<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Generator;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use UnexpectedValueException;

/** Owner codecs borrow a contiguous section; no section is buffered or revisited. */
final readonly class RecordCursor
{
    /** @var Generator<int, list<mixed>, void, Publication> */
    private Generator $rows;
    /** @var (Closure(int): void)|null */
    public ?Closure $checkpoint;

    /**
     * @param iterable<string>|ImageSessionInterface $lines
     * @param array<string,string>|null $expected
     */
    public function __construct(iterable|ImageSessionInterface $lines, ?array $expected = null)
    {
        $this->checkpoint = $lines instanceof ImageSessionInterface ? $lines->checkpoint(...) : null;
        $this->rows = $lines instanceof ImageSessionInterface ? self::image($lines, $expected) : Document::records($lines);
    }

    /**
     * @param array<string,string>|null $expected
     *
     * @return Generator<int, list<mixed>, void, Publication>
     */
    private static function image(ImageSessionInterface $session, ?array $expected): Generator
    {
        foreach (['sources', 'scope', 'schedule'] as $name) {
            yield ['section', $name];
            yield from self::tuples($session, $name, $expected);
        }
        foreach (['summary', 'measurement'] as $name) {
            foreach ($session->records($name) as $unused) {
                throw new UnexpectedValueException('Unexpected data in a reserved snapshot section.');
            }
        }
        foreach (['roster', 'install', 'graph', 'views'] as $name) {
            yield ['section', $name];
            foreach (self::tuples($session, $name, $expected) as $tuple) {
                yield [$name, $tuple];
            }
        }

        return Publication::read($session->terminal(), null);
    }

    /**
     * @param array<string,string>|null $expected
     *
     * @return iterable<list<mixed>>
     */
    private static function tuples(ImageSessionInterface $session, string $name, ?array $expected): iterable
    {
        $digest = $expected === null ? null : hash_init('sha256');
        foreach ($session->records($name) as $row) {
            $tuple = RecordLine::decode($row);
            if ($digest !== null) {
                hash_update($digest, serialize($tuple));
            }
            yield $tuple;
        }
        if ($digest !== null && hash_final($digest, true) !== ($expected[$name] ?? null)) {
            throw new UnexpectedValueException('Snapshot image differs from the accepted transfer.');
        }
    }

    public function at(string $tag): bool
    {
        return ($this->rows->current()[0] ?? null) === $tag;
    }

    /** Decoded records stay live after the iterator reaches its terminal. */
    public function checkMemory(): void
    {
        $this->checkpoint?->__invoke(0);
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

    /** The line format has no physical boundaries before the roster. */
    public function enterHeader(string $tag): void
    {
        if ($this->checkpoint !== null) {
            $this->enter($tag);
        }
    }

    private function enter(string $tag): void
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

    public function publication(): Publication
    {
        if ($this->rows->valid()) {
            throw new UnexpectedValueException('Unexpected snapshot records after the last section.');
        }

        return $this->rows->getReturn();
    }
}
