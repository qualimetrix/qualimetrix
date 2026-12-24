<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

/** The nested fields of a comparison, one per line. */
final class TreeText
{
    /**
     * @param array<mixed> $data
     *
     * @return iterable<string>
     */
    public static function lines(array $data, string $indent = ''): iterable
    {
        foreach ($data as $name => $value) {
            if ($name === 'omitted' && $value === ['added' => 0, 'removed' => 0]) {
                continue;
            }
            $label = $indent . self::label($name);
            if (\is_array($value) && $value !== []) {
                yield $label;
                yield from self::lines($value, $indent . '  ');
            } else {
                yield $label . ' ' . json_encode(PlainText::framed($value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            }
        }
    }

    private static function label(int|string $name): string
    {
        return match (true) {
            $name === 'omitted' => 'Truncated: omitted',
            \is_int($name) => '-',
            default => $name . ':',
        };
    }
}
