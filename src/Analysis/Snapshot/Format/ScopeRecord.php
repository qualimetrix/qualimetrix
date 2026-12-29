<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureScope;

use UnexpectedValueException;

/** Effective configuration and ordered selection inputs, independent of delivery. */
final class ScopeRecord
{
    private const array SELECTORS = [1 => 'root', 'exclude', 'suppress-path', 'suppress-namespace'];

    /** @return list<mixed> */
    public static function encode(CaptureScope $scope): array
    {
        $paths = [];
        foreach ($scope->measurement->paths as $path) {
            $paths[] = $path->value();
        }

        return [
            $scope->configuration, $paths, $scope->exclusions,
            $scope->suppressions['paths'], $scope->suppressions['namespaces'],
            $scope->generated, $scope->autoloadDev, $scope->literalNamespaceSuppression,
        ];
    }

    /** @param list<mixed> $record */
    public static function key(array $record): string
    {
        $hash = hash_init('sha256');
        foreach (self::rows($record) as $row) {
            hash_update($hash, RecordLine::encode($row));
        }

        return hash_final($hash);
    }

    /**
     * @param list<mixed> $record
     *
     * @return iterable<list<mixed>>
     */
    public static function rows(array $record): iterable
    {
        self::validate($record);
        yield ['scope', $record[0], $record[5], $record[6], $record[7]];
        foreach (self::SELECTORS as $index => $tag) {
            $values = $record[$index];
            if (!\is_array($values) || !array_is_list($values)) {
                throw new UnexpectedValueException('Invalid snapshot selectors.');
            }
            foreach ($values as $value) {
                if (!\is_string($value)) {
                    throw new UnexpectedValueException('Invalid snapshot selector.');
                }
                yield [$tag, $value];
            }
        }
    }

    /** @param list<mixed> $record */
    private static function validate(array $record): void
    {
        if (\count($record) !== 8 || !\is_string($record[0]) || $record[0] === ''
            || !\in_array($record[5], ['Include', 'Exclude'], true)
            || !\in_array($record[6], ['Include', 'Exclude'], true)
            || !\is_bool($record[7])
        ) {
            throw new UnexpectedValueException('Invalid snapshot scope.');
        }
    }

    /** @return list<mixed> */
    public static function read(RecordCursor $cursor, int $remaining): array
    {
        [, $configuration, $generated, $autoloadDev, $literal] = $cursor->take('scope', 5);
        $record = [$configuration];
        foreach (self::SELECTORS as $tag) {
            $values = [];
            while ($cursor->at($tag)) {
                $value = $cursor->take($tag, 2)[1];
                if (--$remaining < 0 || !\is_string($value)) {
                    throw new UnexpectedValueException('Invalid or over-budget snapshot selector.');
                }
                $values[] = $value;
            }
            $record[] = $values;
        }

        return [...$record, $generated, $autoloadDev, $literal];
    }
}
