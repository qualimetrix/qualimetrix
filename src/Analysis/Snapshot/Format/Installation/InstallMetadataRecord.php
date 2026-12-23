<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Installation;

use UnexpectedValueException;

/** Composer facts in first-seen group order. Only root omissions have named fields. */
final class InstallMetadataRecord
{
    private const array OMISSION = ['cause', 'candidate', 'startDirectory', 'lastDirectory', 'visitedLevels'];
    private const array WIDTH = [
        'roots' => 2, 'missing' => 2, 'unreadable' => 2,
        'discovery' => 3, 'project' => 3, 'globs' => 3, 'classmap' => 3, 'psr4' => 3,
        'paths' => 3, 'placements' => 3, 'skipped' => 3,
        'files' => 4, 'manifests' => 4, 'vendors' => 4, 'omissions' => 6,
    ];

    /** @return iterable<list<mixed>> */
    public static function encode(string $kind, mixed $facts): iterable
    {
        if (!isset(self::WIDTH[$kind]) || !InstallRecordStream::isList($facts) || $facts === []) {
            throw new UnexpectedValueException('Invalid installation metadata group.');
        }
        yield ['metadata', $kind, \count($facts)];
        foreach ($facts as $fact) {
            if (!\is_array($fact) || ($kind === 'omissions' ? array_keys($fact) !== self::OMISSION : !array_is_list($fact))) {
                throw new UnexpectedValueException('Invalid installation fact.');
            }
            yield from self::encodeFact($kind, $fact);
        }
    }

    /**
     * @param array<mixed> $fact
     *
     * @return iterable<list<mixed>>
     */
    private static function encodeFact(string $kind, array $fact): iterable
    {
        $paths = $fact[1] ?? null;
        if ($kind === 'roots') {
            $paths = $fact;
            yield ['roots', \count($paths)];
        } elseif ($kind === 'project' || ($kind === 'globs' && $paths !== false)) {
            if (!InstallRecordStream::isList($paths) || \count($fact) !== 2) {
                throw new UnexpectedValueException('Invalid installation paths.');
            }
            yield [$kind, $fact[0], \count($paths)];
        } else {
            yield [$kind, ...array_values($fact)];

            return;
        }
        foreach ($paths as $path) {
            yield ['path', $path];
        }
    }

    /** @return array<mixed> */
    public static function decode(string $kind, InstallRecordStream $stream): array
    {
        $width = self::WIDTH[$kind] ?? throw new UnexpectedValueException('Unknown installation fact.');
        $row = $stream->take($kind, $width);
        if ($kind === 'roots') {
            return $stream->strings('path', $row[1]);
        }
        if (!\is_string($row[1])) {
            throw new UnexpectedValueException('Invalid installation metadata key.');
        }

        return match ($kind) {
            'project' => [$row[1], $stream->strings('path', $row[2])],
            'globs' => [$row[1], $row[2] === false ? false : $stream->strings('path', $row[2])],
            'omissions' => self::omission($row),
            default => self::fields($kind, $row),
        };
    }

    /**
     * @param list<mixed> $row
     *
     * @return list<mixed>
     */
    private static function fields(string $kind, array $row): array
    {
        $valid = match ($kind) {
            'files' => InstallAnswerRecord::fingerprint($row[2], $row[3]),
            'vendors' => \is_string($row[2]) && ($row[3] === null || \is_string($row[3])),
            'manifests' => \in_array($row[2], ['invalid', 'read'], true) && \is_string($row[3]),
            default => self::mapping($kind, $row[2] ?? null),
        };
        if (!$valid) {
            throw new UnexpectedValueException('Invalid installation metadata.');
        }

        return \array_slice($row, 1);
    }

    private static function mapping(string $kind, mixed $value): bool
    {
        return match ($kind) {
            'psr4', 'classmap' => \is_string($value),
            'skipped' => \is_int($value) && $value > 0,
            default => $value === null || \is_string($value),
        };
    }

    /**
     * @param list<mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function omission(array $row): array
    {
        [, $cause, $candidate, $start, $last, $levels] = $row;
        $valid = match ($cause) {
            'unresolvable' => [$start, $last, $levels] === [null, null, 0],
            'filesystem-root', 'walk-limit' => \is_string($start) && \is_string($last) && \is_int($levels) && $levels > 0,
            default => false,
        };
        if (!$valid || !\is_string($candidate)) {
            throw new UnexpectedValueException('Invalid Composer root omission.');
        }

        return array_combine(self::OMISSION, \array_slice($row, 1));
    }
}
