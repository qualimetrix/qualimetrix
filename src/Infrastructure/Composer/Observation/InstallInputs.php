<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

/** Passive reads preserve ordinary failures; additional reads require a complete local regular file. */
final readonly class InstallInputs
{
    public function __construct(public InstallProof $proof, public bool $additional = false) {}

    public static function canObservePaths(): bool
    {
        // Exact placement must enumerate ancestors from the filesystem root.
        // PHP allows the caller to tighten this restriction during an invocation.
        return (string) \ini_get('open_basedir') === '';
    }

    public function reserve(int $bytes = 0, int $entries = 1): void
    {
        if ($this->additional) {
            $this->proof->budget->require($entries, $bytes);
        }
    }

    /** @param array<mixed> $values */
    public function record(string $kind, array $values): void
    {
        $this->proof->record($kind, $values);
        $this->reserve(0, 0);
    }

    public function uncertain(): void
    {
        $this->proof->complete = false;
        if ($this->additional) {
            throw new DeclarationObservationUnavailable();
        }
    }

    public function missing(string $path): void
    {
        if (!self::canObservePaths()) {
            $this->uncertain();

            return;
        }
        $this->proof->missing($path);
        $parent = $this->existingParent($path);
        if ($parent === null) {
            $this->uncertain();

            return;
        }
        if (is_link($path) || file_exists($path) || !is_readable($parent) || !is_executable($parent)) {
            $this->uncertain();
        }
    }

    private function existingParent(string $path): ?string
    {
        // Even a passive miss walks ancestors solely for the proof. Charge each prefix before dirname.
        while ($this->proof->budget->reserve(1, \strlen($path))) {
            $parent = \dirname($path);
            if (is_dir($parent) || $parent === $path) {
                return $parent;
            }
            if (is_link($parent) || file_exists($parent)) {
                return null;
            }
            $path = $parent;
        }

        return null;
    }

    public function metadata(string $path): string|false
    {
        $bytes = $this->additional ? $this->bounded($path, true) : $this->read($path);
        if ($bytes === false) {
            $this->proof->unreadable($path);
        } elseif ($this->additional || $this->proof->admitMetadata($path, \strlen($bytes))) {
            $this->proof->fingerprint($path, \strlen($bytes), hash('sha256', $bytes));
        }
        $this->reserve();

        return $bytes;
    }

    public function read(string $path): string|false
    {
        if ($this->additional) {
            return $this->bounded($path);
        }

        $before = $this->observeFile($path);
        $bytes = @file_get_contents($path);
        if ($bytes === false || $before === false || !$this->regular($before, \strlen($bytes))
            || !InstallFile::unchanged($path, $before)
        ) {
            $this->proof->complete = false;
        } else {
            $this->proof->consumed($path, InstallFile::identity($before));
        }

        return $bytes;
    }

    /** Protect a live probe without adding a read to the installation evidence. */
    public function protectFile(string $path): void
    {
        if ($this->proof->protect !== null) {
            $this->observeFile($path);
        }
    }

    /** @return array<int|string, int>|false */
    private function observeFile(string $path): array|false
    {
        $stat = InstallFile::inspect($path);
        $protect = $this->proof->protect;
        if ($protect !== null && ($identity = FileIdentity::ofRegularFile($stat)) !== null) {
            $protect($identity);
        }

        return $stat;
    }

    /** @return array<int|string, int> */
    private function inspect(string $path): array
    {
        $this->reserve(\strlen($path));
        clearstatcache(true, $path);
        $before = $this->observeFile($path);
        if ($before === false || $before['size'] < 0 || !$this->regular($before, $before['size'])) {
            throw new DeclarationObservationUnavailable();
        }

        return $before;
    }

    private function bounded(string $path, bool $isMetadata = false): string
    {
        $before = $this->inspect($path);
        $size = $before['size'];
        if ($isMetadata && !$this->proof->admitMetadata($path, $size)) {
            throw new DeclarationObservationUnavailable();
        }
        $this->proof->budget->admit($size);
        $bytes = InstallFile::readExactly($path, $before, $size);
        $this->proof->consumed($path, InstallFile::identity($before));
        $this->reserve();

        return $bytes;
    }

    /** @param array<int|string, int> $stat */
    private function regular(array $stat, int $size): bool
    {
        return ($stat['mode'] & 0o170000) === 0o100000 && $stat['size'] === $size;
    }

    public function sentinels(): void
    {
        foreach ($this->proof->pendingSentinels() as [$path, $resolved]) {
            if ($resolved && is_file($path)) {
                $this->fingerprint($path);
            } else {
                $this->missing($path);
            }
        }
        foreach ($this->proof->identities() as $path => $identity) {
            clearstatcache(true, $path);
            $current = $this->observeFile($path);
            if ($current === false || InstallFile::identity($current) !== $identity) {
                $this->proof->complete = false;
            }
        }
    }

    private function fingerprint(string $path): void
    {
        $before = $this->inspect($path);
        if (!$this->proof->admitMetadata($path, $before['size'])) {
            throw new DeclarationObservationUnavailable();
        }
        $digest = InstallFile::digestExactly($path, $before);
        $this->proof->consumed($path, InstallFile::identity($before));
        $this->proof->fingerprint($path, $before['size'], $digest);
        $this->reserve();
    }
}
