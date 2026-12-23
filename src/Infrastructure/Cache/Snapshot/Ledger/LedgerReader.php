<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use Generator;

use HashContext;
use JsonException;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;

/** Consume a line only when requested. An iterator failure is not a format error. */
final class LedgerReader
{
    /** @var Generator<mixed, mixed, mixed, void> */
    private readonly Generator $lines;
    private readonly HashContext $digest;
    private bool $started = false;
    private int $remaining = LedgerLimits::DOCUMENT_BYTES;

    /** @param iterable<mixed> $lines */
    public function __construct(iterable $lines)
    {
        $this->lines = self::lines($lines);
        $this->digest = hash_init('sha256');
    }

    /**
     * @param iterable<mixed> $lines
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private static function lines(iterable $lines): Generator
    {
        foreach ($lines as $line) {
            yield $line;
        }
    }

    private function nextLine(): string
    {
        if ($this->started) {
            $this->lines->next();
        }
        $this->started = true;
        $line = $this->lines->current();
        if (!\is_string($line) || \strlen($line) > min(LedgerLimits::LINE_BYTES, $this->remaining)) {
            throw new InvalidLedger();
        }
        $this->remaining -= \strlen($line);

        return $line;
    }

    /** @return list<mixed> */
    public function read(string $tag, int ...$fields): array
    {
        $line = $this->nextLine();
        try {
            $row = json_decode($line, false, 4, \JSON_THROW_ON_ERROR);
            if (!\is_array($row) || !array_is_list($row) || !\in_array(\count($row), $fields, true) || $row[0] !== $tag
                || json_encode($row, \JSON_THROW_ON_ERROR) . "\n" !== $line) {
                throw new InvalidLedger();
            }
        } catch (JsonException) {
            throw new InvalidLedger();
        }
        if ($tag !== 'end') {
            hash_update($this->digest, $line);
        }

        return $row;
    }

    public function finish(): void
    {
        $trailer = $this->read('end', 2);
        if ($trailer[1] !== hash_final($this->digest)) {
            throw new InvalidLedger();
        }
        $this->lines->next();
        if ($this->lines->valid()) {
            throw new InvalidLedger();
        }
    }
}
