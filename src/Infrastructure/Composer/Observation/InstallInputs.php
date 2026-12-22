<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

/** Passive reads preserve ordinary failures; additional reads require a complete local regular file. */
final readonly class InstallInputs
{
    public function __construct(public InstallProof $proof, public bool $additional = false) {}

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
        $this->proof->observed($path);
        $this->record('missing', [$path]);
        $parent = \dirname($path);
        while (!is_dir($parent) && $parent !== \dirname($parent)) {
            if (is_link($parent) || file_exists($parent)) {
                $this->uncertain();

                return;
            }
            $parent = \dirname($parent);
        }
        if (is_link($path) || file_exists($path) || !is_readable($parent) || !is_executable($parent)) {
            $this->uncertain();
        }
    }

    public function metadata(string $path): string|false
    {
        $this->proof->observed($path);
        $bytes = $this->additional ? $this->bounded($path, true) : $this->read($path);
        if (!$this->additional && $bytes !== false && !$this->proof->admitMetadata($path, \strlen($bytes))) {
            return $bytes;
        }
        $this->record('files', [
            $path,
            $bytes === false ? null : \strlen($bytes),
            $bytes === false ? null : hash('sha256', $bytes),
        ]);
        $this->reserve();

        return $bytes;
    }

    public function read(string $path): string|false
    {
        if ($this->additional) {
            return $this->bounded($path);
        }

        $before = InstallFile::inspect($path);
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

    /** @return array<int|string, int> */
    private function inspect(string $path): array
    {
        $this->reserve(\strlen($path));
        clearstatcache(true, $path);
        $before = InstallFile::inspect($path);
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
            $current = InstallFile::inspect($path);
            if ($current === false || InstallFile::identity($current) !== $identity) {
                $this->proof->complete = false;
            }
        }
    }

    private function fingerprint(string $path): void
    {
        $before = $this->inspect($path);
        $this->proof->observed($path);
        if (!$this->proof->admitMetadata($path, $before['size'])) {
            throw new DeclarationObservationUnavailable();
        }
        $digest = InstallFile::digestExactly($path, $before);
        $this->proof->consumed($path, InstallFile::identity($before));
        $this->record('files', [$path, $before['size'], $digest]);
        $this->reserve();
    }
}
