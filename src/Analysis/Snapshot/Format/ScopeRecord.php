<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureScope;
use UnexpectedValueException;

/** Effective configuration and ordered selection inputs, independent of delivery. */
final class ScopeRecord
{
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
        if (\count($record) !== 8 || !\is_string($record[0]) || $record[0] === ''
            || !\in_array($record[5], ['Include', 'Exclude'], true)
            || !\in_array($record[6], ['Include', 'Exclude'], true)
            || !\is_bool($record[7])
        ) {
            throw new UnexpectedValueException('Invalid snapshot scope.');
        }
        self::validateSelectors($record);

        return hash('sha256', RecordLine::encode($record));
    }

    /** @param list<mixed> $record */
    private static function validateSelectors(array $record): void
    {
        foreach ([$record[1], $record[2], $record[3], $record[4]] as $list) {
            if (!\is_array($list) || !array_is_list($list) || !array_all($list, static fn(mixed $value): bool => \is_string($value))) {
                throw new UnexpectedValueException('Invalid snapshot selectors.');
            }
        }
    }
}
