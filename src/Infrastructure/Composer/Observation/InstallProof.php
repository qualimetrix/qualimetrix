<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Infrastructure\Composer\Contract\ComposerRootOmission;
use Qualimetrix\Infrastructure\Composer\LocatedComposerRoots;

/** The placement cache survives a rejected collection, as do the facts that populated it. */
final class InstallProof
{
    public private(set) ?object $anchor = null;
    public bool $complete = true;

    /** @var array<string, list<array<mixed>>> */
    private array $facts = [];

    /** @var list<string> */
    private array $roots = [];

    /** @var array<string, array{string, ?string}> */
    private array $vendors = [];

    /** @var array<string, int> Largest metadata length charged for each path, including negative observations. */
    private array $observed = [];

    /** @var array<string, list<int>> */
    private array $identities = [];

    public function __construct(public readonly InstallBudget $budget) {}

    public function discovered(string $path, string|ComposerRootOmission $root): void
    {
        $this->record('discovery', [$path, \is_string($root) ? $root : null]);
    }

    /** @param list<string> $paths */
    public function bind(object $anchor, string $project, array $paths, LocatedComposerRoots $located): void
    {
        $canonical = realpath($project);
        $manifest = rtrim($canonical === false ? $project : $canonical, '/') . '/composer.json';
        if ($this->anchor !== null || !isset($this->observed[$manifest])) {
            $this->discard();

            return;
        }
        $this->anchor = $anchor;
        $this->record('project', [$project, $paths]);
        $this->record('roots', $located->roots);
        if ($this->budget->reserve(1 + \count($located->roots), 0)) {
            $this->roots = [$canonical === false ? $project : $canonical, ...$located->roots];
        }
        foreach ($located->omissions as $omission) {
            $this->record('omissions', (array) $omission);
            $this->complete = false;
        }
    }

    public function observed(string $path): void
    {
        if ($this->budget->reserve(1, \strlen($path))) {
            $this->observed[$path] ??= 0;
        }
    }

    public function admitMetadata(string $path, int $length): bool
    {
        $charged = $this->observed[$path] ?? 0;
        if (!$this->budget->sentinel(max(0, $length - $charged))) {
            $this->discard();

            return false;
        }
        $this->observed[$path] = max($charged, $length);

        return true;
    }

    public function vendor(string $root, string $path, ?string $resolved): void
    {
        $this->record('vendors', [$root, $path, $resolved]);
        if ($this->budget->reserve(1, \strlen($root))) {
            $this->vendors[$root] = [$path, $resolved];
        }
    }

    /** @return iterable<string> */
    public function pendingVendors(): iterable
    {
        foreach ($this->roots as $root) {
            if (!isset($this->vendors[$root])) {
                yield $root;
            }
        }
    }

    /** @param list<int> $identity */
    public function consumed(string $path, array $identity): void
    {
        if (!$this->budget->reserve(1 + \count($identity), \strlen($path))) {
            $this->discard();

            return;
        }
        $this->identities[$path] ??= $identity;
        if ($this->identities[$path] !== $identity) {
            $this->complete = false;
        }
    }

    /** @return iterable<array{string, bool}> Path and whether its directory resolved with exact spelling. */
    public function pendingSentinels(): iterable
    {
        foreach ($this->roots as $root) {
            foreach (['composer.json', 'composer.lock'] as $name) {
                $path = rtrim($root, '/') . '/' . $name;
                if (!isset($this->observed[$path])) {
                    yield [$path, true];
                }
            }
        }
        foreach ($this->vendors as [$configured, $resolved]) {
            $directory = rtrim($resolved ?? $configured, '/');
            foreach (['/composer/installed.json', '/composer/autoload_classmap.php'] as $suffix) {
                $this->budget->require(1, \strlen($directory) + \strlen($suffix));
                $path = $directory . $suffix;
                if (!isset($this->observed[$path])) {
                    yield [$path, $resolved !== null];
                }
            }
        }
    }

    /** @return array<string, list<int>> */
    public function identities(): array
    {
        return $this->identities;
    }

    /** @param array<mixed> $values */
    public function record(string $kind, array $values): void
    {
        if (!$this->budget->reserve(1, \strlen($kind)) || !$this->charge($values)) {
            $this->discard();

            return;
        }
        $this->facts[$kind][] = $values;
    }

    /** @param array<mixed> $values */
    private function charge(array $values): bool
    {
        if (!$this->budget->reserve(\count($values), 0)) {
            return false;
        }
        foreach ($values as $value) {
            if (\is_string($value) && !$this->budget->reserve(0, \strlen($value))) {
                return false;
            }
            if (\is_array($value) && !$this->charge($value)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function facts(): array
    {
        return $this->facts;
    }

    public function discard(): void
    {
        $this->anchor = null;
        $this->roots = $this->vendors = $this->observed = $this->identities = [];
        $this->facts = [];
        $this->budget->invalidate();
    }
}
