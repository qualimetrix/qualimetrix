<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Manual\Contract\Catalog;

/**
 * The command that explains what was refused.
 *
 * Reads the refusal and the running command only: a refusal is also printed
 * when the container could not be built. `ManualAddressesTest` proves that the
 * manual answers what is named here.
 */
final class ManualPointer
{
    /** Commands of the framework, and `man`, whose refusal is answered by its front page. */
    private const array WITHOUT_ENTRY = ['list', 'help', 'completion', '_complete', ManualCommandLine::NAME];

    /** @param ?string $command the running command, null when none is */
    public static function to(?RefusalInterface $refusal, ?string $command): string
    {
        $sources = $refusal?->sources() ?? [];
        if (self::isAbout($sources, ConfigurationSource::BaselineFile)) {
            return ManualCommandLine::ofWords(Catalog::Guide->value, 'baseline');
        }
        $position = $refusal?->position();
        // The command line has no document to hold a position.
        if ($position === null || self::isAbout($sources, ConfigurationSource::CommandLine)) {
            return self::toCommand($command);
        }

        return self::isPresetName($sources, $position)
            ? ManualCommandLine::ofWords(Catalog::Guide->value, 'presets')
            : self::toKey(self::known($position));
    }

    private static function toCommand(?string $command): string
    {
        return $command === null || \in_array($command, self::WITHOUT_ENTRY, true)
            ? ManualCommandLine::ofWords()
            : ManualCommandLine::ofCommand($command);
    }

    /** @param list<ConfigurationOrigin> $sources */
    private static function isAbout(array $sources, ConfigurationSource $source): bool
    {
        return array_any($sources, static fn(ConfigurationOrigin $origin): bool => $origin->source() === $source);
    }

    /**
     * A refused preset name is its own position; inside a preset the position is a key.
     *
     * @param list<ConfigurationOrigin> $sources
     */
    private static function isPresetName(array $sources, RefusedPosition $position): bool
    {
        return array_any(
            $sources,
            static fn(ConfigurationOrigin $origin): bool => $origin->source() === ConfigurationSource::Preset && $position->segments === [$origin->locator()],
        );
    }

    /**
     * The path without a last segment that is the refused name itself.
     *
     * @return list<string>
     */
    private static function known(RefusedPosition $position): array
    {
        $segments = $position->segments;
        if ($position->closed && !\in_array($position->written, $position->accepted, true) && end($segments) === $position->written) {
            array_pop($segments);
        }

        return $segments;
    }

    /** @param list<string> $path */
    private static function toKey(array $path): string
    {
        $root = $path[0] ?? null;
        // `layers[0]` is an element of `layers`.
        $below = isset($path[1]) ? explode('[', $path[1])[0] : null;

        return match (true) {
            $root === 'rules' => ManualCommandLine::ofWords(Catalog::Rule->value, $below),
            $root === 'architecture' && $below !== null => ManualCommandLine::ofWords(Catalog::Config->value, 'architecture.' . $below),
            default => ManualCommandLine::ofWords(Catalog::Config->value, $root),
        };
    }
}
