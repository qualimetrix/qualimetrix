<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\RuleConfiguration;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;

/** Bare names and ineffective deletions cannot change the active set of limits. */
final class NamespaceLimitWrites
{
    /** @param list<array{path: list<string>, writer: Provenance, effective: bool, ...}> $removals */
    public static function deactivation(?ResolvedValueInterface $limits, string $producer, array $removals): ?Provenance
    {
        if (self::latestPair($limits) !== null) {
            return null;
        }
        $path = ['rules', $producer, 'namespace', 'limits'];
        foreach (array_reverse($removals) as $removal) {
            if ($removal['effective'] && \array_slice($removal['path'], 0, -1) === $path) {
                return $removal['writer'];
            }
        }
        return null;
    }

    public static function latestPair(?ResolvedValueInterface $limits): ?Provenance
    {
        if (!$limits instanceof ResolvedMapInterface) {
            return null;
        }
        $latest = null;
        foreach ($limits->entries() as $body) {
            if (!$body instanceof ResolvedMapInterface) {
                continue;
            }
            foreach ($body->contributors() as $writer) {
                if ($latest === null || $writer->layerIndex >= $latest->layerIndex) {
                    $latest = $writer;
                }
            }
        }
        return $latest;
    }
}
