<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;

final class MetricOutput
{
    public static function encode(mixed $value): string
    {
        $flags = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;
        $precision = \ini_get('serialize_precision');
        if ($precision === '-1') {
            return json_encode($value, $flags);
        }
        if ($precision === false || !\function_exists('ini_set')) {
            throw new SnapshotFailure('Cannot guarantee round-trip metric precision.');
        }
        try {
            if (ini_set('serialize_precision', '-1') === false) {
                throw new SnapshotFailure('Cannot set serialize_precision for metric output.');
            }

            return json_encode($value, $flags);
        } finally {
            if (\ini_get('serialize_precision') !== $precision && ini_set('serialize_precision', $precision) === false) {
                throw new SnapshotFailure('Cannot restore serialize_precision after metric output.');
            }
        }
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function lines(array $answer): iterable
    {
        yield from self::record('Measurement', $answer['measurement'], '');
        unset($answer['measurement']);
        yield from self::record('Snapshot', $answer, '');
    }

    /**
     * Keep each row's scalar facts together and indent its independent previews.
     *
     * @param array<array-key,mixed> $record
     *
     * @return iterable<string>
     */
    private static function record(string $label, array $record, string $indent): iterable
    {
        $fields = [];
        $children = [];
        foreach ($record as $name => $value) {
            if (\is_array($value)) {
                $children[$name] = $value;
            } else {
                $fields[] = $name . '=' . self::token($value);
            }
        }
        yield $indent . $label . ': ' . implode('  ', $fields);
        foreach ($children as $name => $child) {
            yield from self::section((string) $name, $child, $indent . '  ');
        }
    }

    /**
     * @param array<array-key,mixed> $section
     *
     * @return iterable<string>
     */
    private static function section(string $label, array $section, string $indent): iterable
    {
        $preview = isset($section['items'], $section['total'], $section['omitted']);
        if (!$preview && !array_is_list($section)) {
            yield from self::record($label, $section, $indent);

            return;
        }
        $items = $preview ? $section['items'] : $section;
        $extra = isset($section['singletons']) ? '  singletons=' . $section['singletons'] : '';
        yield $indent . $label . ': ' . \count($items) . ' of ' . ($section['total'] ?? \count($items)) . $extra;
        foreach ($items as $index => $item) {
            if (\is_array($item)) {
                yield from self::record((string) ($index + 1), $item, $indent . '  ');
            } else {
                yield $indent . '  ' . self::token($item);
            }
        }
        yield from PlainText::truncated($label, \count($items), $section['omitted'] ?? 0, $indent);
    }

    private static function token(mixed $value): string
    {
        return \is_string($value) ? PlainText::name($value) : self::encode($value);
    }
}
