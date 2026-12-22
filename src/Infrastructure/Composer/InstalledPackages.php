<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Psr\Log\LoggerInterface;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;

/** Composer package paths are relative to the installed.json directory. */
final readonly class InstalledPackages
{
    public function __construct(private LoggerInterface $logger) {}

    /** @return iterable<array{mixed, string}> */
    public function mappings(string $vendor, ?InstallInputs $inputs): iterable
    {
        $inputs?->reserve(\strlen($vendor) + \strlen('/composer/'));
        $base = $vendor . '/composer/';
        $inputs?->reserve(\strlen($base) + \strlen('installed.json'));
        $packages = $this->decode($base . 'installed.json', $inputs)['packages'] ?? null;
        if (!\is_array($packages)) {
            return;
        }
        foreach ($packages as $package) {
            if (\is_array($package)) {
                $directory = $this->directory($base, $package['install-path'] ?? '', $inputs);
                yield [$package['autoload']['psr-4'] ?? null, $directory];
            }
        }
    }

    private function directory(string $base, mixed $path, ?InstallInputs $inputs): string
    {
        if ($inputs?->additional === true) {
            if (!\is_string($path)) {
                throw new DeclarationObservationUnavailable();
            }
            $inputs->reserve(\strlen($base) + \strlen($path), 3);
        }

        return $base . $path;
    }

    /**
     * One manifest, and what it cost to not get one.
     *
     * The three ways of ending up with nothing are not the same answer, and
     * collapsing them is what made a damaged manifest indistinguishable from a
     * project that simply has none. Absent is legitimate and stays silent: the
     * run already says it found no install to follow classes through. Present
     * but unopenable, and present but not JSON, are states of the analysed
     * tree that change published metrics — DIT stops one link early and the
     * class becomes external coupling — while every message downstream names a
     * different cause. Each is reported here, where the cause is still known.
     *
     * @return array<string, mixed>
     */
    private function decode(string $file, ?InstallInputs $inputs): array
    {
        if (!is_file($file)) {
            $inputs?->missing($file);

            return [];
        }

        $raw = $inputs?->metadata($file) ?? @file_get_contents($file);

        if ($raw === false) {
            $this->logger->warning(\sprintf(
                'Cannot read "%s": the file exists but could not be opened. '
                . 'Classes it would place are treated as if the file declared nothing.',
                $file,
            ));

            return [];
        }

        $decoded = json_decode($raw, true);

        if (\is_array($decoded)) {
            return $decoded;
        }
        if ($inputs?->additional !== true) {
            $this->invalid($file);
        }

        return [];
    }

    private function invalid(string $file): void
    {
        $this->logger->warning(\sprintf(
            'Cannot use "%s": %s. Classes it would place are treated as if the file declared nothing.',
            $file,
            json_last_error() === \JSON_ERROR_NONE
                ? 'the top-level value is not a JSON object'
                : 'invalid JSON — ' . json_last_error_msg(),
        ));
    }
}
