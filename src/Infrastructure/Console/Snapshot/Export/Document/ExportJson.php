<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Export\Document;

use Qualimetrix\Core\SourceText\SourceBytes;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Traversable;

/** Reversible source bytes, including literal percent escapes, in an incremental document. */
final class ExportJson
{
    /**
     * Exhaust the same immutable projection before committing a prefix to a stream.
     *
     * @param callable(): array<string,mixed> $document
     *
     * @return iterable<string>
     */
    public static function checked(callable $document, int $remaining): iterable
    {
        foreach (self::chunks($document()) as $chunk) {
            $remaining -= \strlen($chunk);
            if ($remaining < 0) {
                throw new SnapshotFailure('The JSON export exceeds the snapshot output budget.');
            }
        }

        return self::chunks($document());
    }

    /**
     * @param array<string,mixed> $document
     *
     * @return iterable<string>
     */
    private static function chunks(array $document): iterable
    {
        $buffer = '';
        foreach (self::tokens($document) as $token) {
            $buffer .= $token;
            if (\strlen($buffer) >= 65536) {
                yield $buffer;
                $buffer = '';
            }
        }
        yield $buffer . "\n";
    }

    /** @return iterable<string> */
    private static function tokens(mixed $value): iterable
    {
        if (!\is_array($value) && !$value instanceof Traversable) {
            yield self::scalar($value);
            return;
        }
        $list = $value instanceof Traversable || array_is_list($value);
        yield $list ? '[' : '{';
        $separator = '';
        foreach ($value as $key => $item) {
            yield $separator;
            $separator = ',';
            if (!$list) {
                yield json_encode((string) $key, \JSON_THROW_ON_ERROR) . ':';
            }
            yield from self::tokens($item);
        }
        yield $list ? ']' : '}';
    }

    private static function scalar(mixed $value): string
    {
        return json_encode(\is_string($value) ? SourceBytes::framed($value) : $value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
