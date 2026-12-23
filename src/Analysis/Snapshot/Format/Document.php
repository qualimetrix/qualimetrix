<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use HashContext;
use UnexpectedValueException;

/** Incremental framing shared by the early source batch and the final owner sections. */
final class Document
{
    public const string HEADER = "[\"qmx-snapshot\",1]\n";
    public const int MAX_BYTES = 536_870_912;

    private readonly HashContext $hash;
    private int $bytes = 0;

    public function __construct()
    {
        $this->hash = hash_init('sha256');
    }

    /** @param list<mixed> $record */
    public function line(array $record): string
    {
        $line = ($this->bytes === 0 ? self::HEADER : '') . RecordLine::encode($record);
        $this->consume($line);

        return $line;
    }

    public function finish(Publication $publication): string
    {
        $line = $publication->terminal(hash_final($this->hash));
        $this->charge($line);

        return $line;
    }

    /**
     * The owner decoders must exhaust the iterator and check the returned publication
     * before exposing any of their results.
     *
     * @param iterable<string> $lines
     *
     * @return Generator<int, list<mixed>, void, Publication>
     */
    public static function records(iterable $lines): Generator
    {
        $document = new self();
        $publication = null;
        foreach ($lines as $line) {
            if ($publication !== null) {
                throw new UnexpectedValueException('Trailing snapshot data.');
            }
            if ($document->bytes === 0) {
                if ($line !== self::HEADER) {
                    throw new UnexpectedValueException('Unsupported snapshot header.');
                }
                $document->consume($line);
                continue;
            }
            if (str_starts_with($line, '["end",')) {
                $document->charge($line);
                $publication = Publication::read($line, hash_final($document->hash));
                continue;
            }
            $document->consume($line);
            yield RecordLine::decode($line);
        }

        return $publication ?? throw new UnexpectedValueException('Incomplete snapshot.');
    }

    private function consume(string $line): void
    {
        $this->charge($line);
        hash_update($this->hash, $line);
    }

    private function charge(string $line): void
    {
        $this->bytes += \strlen($line);
        if ($this->bytes > self::MAX_BYTES) {
            throw new UnexpectedValueException('Snapshot exceeds the byte limit.');
        }
    }
}
