<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Qualimetrix\Core\Symbol\SymbolLevel;
use UnexpectedValueException;

final class MeasurementDefinition
{
    /** @param list<mixed> $metadata */
    public static function target(string $level, string $key, array $metadata): string
    {
        if (SymbolLevel::tryFrom($level) === null || $key === '' || str_contains($key, ':')
            || \count($metadata) !== 4 || !self::origin($level, $key, $metadata)
            || !MeasurementQuality::definition($level, $key, $metadata)) {
            throw new UnexpectedValueException('Invalid metric definition.');
        }
        [$storage, $origin] = $metadata;

        return self::storageTarget($level, $storage, $origin);
    }

    private static function storageTarget(string $level, mixed $storage, mixed $origin): string
    {
        $target = $storage === 'logical' ? 'logical' : $level;
        $scope = match ($target) {
            'logical' => $level === 'class' && $origin === 'measured' ? 'logical' : false,
            'class', 'callable' => 'declaration',
            default => 'aggregate',
        };
        if ($scope === false || $storage !== $scope) {
            throw new UnexpectedValueException('Invalid metric scope.');
        }

        return $target;
    }

    /** @param list<mixed> $metadata */
    private static function origin(string $level, string $key, array $metadata): bool
    {
        [, $origin, $source, $detail] = $metadata;
        if ($origin === 'measured') {
            return [$source, $detail] === [null, null];
        }
        if (!\is_string($source) || !\is_string($detail) || \in_array('', [$source, $detail], true)) {
            return false;
        }
        if ($origin === 'aggregation') {
            return $key === $source . '.' . $detail;
        }

        return \in_array($origin, ['builtin', 'configured'], true) && self::formulaSource($level, $source);
    }

    private static function formulaSource(string $level, string $source): bool
    {
        return match ($level) {
            'class', 'namespace' => $source === $level,
            'project' => \in_array($source, ['project', 'namespace'], true),
            default => false,
        };
    }
}
