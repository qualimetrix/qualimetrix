<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;

/** Identity and name collisions among the targets of one console run. */
final class TargetCollisions
{
    /**
     * @param array<string, TargetIdentity> $judged
     * @param array<string, string> $siblings
     */
    public static function assertCacheClearSafe(array $judged, array $siblings, string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $root = AbsolutePath::fromString($directory)->canonicalize()->value();
        foreach ($judged as $subject => $target) {
            $sibling = $siblings[$subject] ?? null;
            if (self::within($target->path?->value(), $root) || self::within($sibling, $root)) {
                throw EnvironmentRefusal::aboutFile($target->spelling, 'clear cache', 'cache directory contains a claimed output target');
            }
        }
    }

    private static function within(?string $path, string $root): bool
    {
        return $path !== null && str_starts_with(rtrim($path, '/') . '/', rtrim($root, '/') . '/');
    }

    public static function overlaps(?FileIdentity $identity, ?FileIdentity $other): bool
    {
        return $identity !== null && $other !== null && $identity->sameAs($other);
    }

    /**
     * @param array<string, TargetIdentity> $judged
     */
    public static function assertBeforeClaim(array $judged, ?FileIdentity $standardOutput): void
    {
        $previous = [];
        foreach ($judged as $subject => $target) {
            $identity = self::identityOf($target);
            foreach ($previous as [$otherSubject, $otherTarget, $otherIdentity]) {
                if (self::sameBeforeClaim($target, $identity, $otherTarget, $otherIdentity)) {
                    self::refuseCollision($judged, $subject, $otherSubject, $identity);
                }
            }
            self::assertSeparateFromStandardOutput($judged, $subject, $identity, $standardOutput);
            $previous[] = [$subject, $target, $identity];
        }
    }

    /**
     * @param iterable<string, ?FileIdentity> $claimed
     * @param array<string, TargetIdentity> $judged
     */
    public static function assertAfterClaim(iterable $claimed, array $judged, ?FileIdentity $standardOutput): void
    {
        $previous = [];
        foreach ($claimed as $subject => $identity) {
            if ($judged[$subject]->descriptor !== null && !self::overlaps($identity, self::identityOf($judged[$subject]))) {
                throw EnvironmentRefusal::aboutContention($judged[$subject]->spelling, 'descriptor identity changed during claim');
            }
            $path = $judged[$subject]->path?->value();
            foreach ($previous as [$otherSubject, $otherIdentity, $otherPath]) {
                if (self::sameTarget($identity, $path, $otherIdentity, $otherPath)) {
                    self::refuseCollision($judged, $subject, $otherSubject, $identity);
                }
            }
            if ($identity !== null) {
                self::assertSeparateFromStandardOutput($judged, $subject, $identity, $standardOutput);
            }
            $previous[] = [$subject, $identity, $path];
        }
    }

    private static function sameBeforeClaim(
        TargetIdentity $target,
        ?FileIdentity $identity,
        TargetIdentity $otherTarget,
        ?FileIdentity $otherIdentity,
    ): bool {
        return self::sameTarget($identity, $target->path?->value(), $otherIdentity, $otherTarget->path?->value());
    }

    private static function sameTarget(?FileIdentity $identity, ?string $path, ?FileIdentity $otherIdentity, ?string $otherPath): bool
    {
        return ($identity !== null && $otherIdentity !== null && $identity->sameAs($otherIdentity))
            || ($path !== null && $path === $otherPath);
    }

    public static function identityOf(TargetIdentity $target): ?FileIdentity
    {
        if ($target->descriptor !== null) {
            return ProcessStreams::identity($target->descriptor);
        }

        return $target->identity;
    }

    /** @param array<string, TargetIdentity> $judged */
    private static function assertSeparateFromStandardOutput(
        array $judged,
        string $subject,
        ?FileIdentity $identity,
        ?FileIdentity $standardOutput,
    ): void {
        if ($judged[$subject]->descriptor !== null && $judged[$subject]->descriptor !== 1) {
            return;
        }
        if ($identity !== null && $standardOutput !== null && $identity->sameAs($standardOutput)) {
            self::refuseCollision($judged, $subject, 'standard output', $identity);
        }
    }

    /** @param array<string, TargetIdentity> $judged */
    private static function refuseCollision(array $judged, string $subject, string $other, ?FileIdentity $identity): void
    {
        if ($identity !== null && $identity->isCharacterDevice() && self::isAllowedCharacterDevice($identity)) {
            return;
        }

        throw EnvironmentRefusal::aboutFile(
            $judged[$subject]->spelling,
            'use',
            \sprintf('%s and %s name the same output target', $subject, $other),
        );
    }

    private static function isAllowedCharacterDevice(FileIdentity $identity): bool
    {
        $null = stat('/dev/null');
        if ($null !== false && $identity->sameAs(FileIdentity::fromStat($null))) {
            return true;
        }

        foreach ([1, 2] as $fd) {
            $standard = ProcessStreams::identity($fd);
            if ($standard !== null && $identity->sameAs($standard)) {
                $handle = $fd === 1 ? \STDOUT : \STDERR;
                if (stream_isatty($handle)) {
                    return true;
                }
            }
        }

        return false;
    }
}
