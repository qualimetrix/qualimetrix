<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Closure;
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

    /** @var array<string, MetadataPath> */
    private array $observed = [];

    /** @var array<string, list<int>> */
    private array $identities = [];

    /** @param (Closure(int, int): void)|null $protect */
    public function __construct(public readonly InstallBudget $budget, public readonly ?Closure $protect = null) {}

    /** Protect a live probe without including it in the serialized evidence. */
    public function protectFile(string $path): void
    {
        if ($this->protect !== null) {
            InstallFile::inspect($path, $this->protect);
        }
    }

    public function discovered(string $path, string|ComposerRootOmission $root): void
    {
        $this->record('discovery', [$path, \is_string($root) ? $root : null]);
    }

    /** @param list<string> $paths */
    public function bind(object $anchor, string $canonical, string $project, array $paths, LocatedComposerRoots $located): void
    {
        if ($this->anchor !== null || !$this->budget->valid) {
            $this->discard();

            return;
        }
        $this->anchor = $anchor;
        $this->record('project', [$project, $paths]);
        $this->record('roots', $located->roots);
        if ($this->budget->reserve(1 + \count($located->roots), \strlen($canonical))) {
            $this->roots = [$canonical, ...$located->roots];
        }
        foreach ($located->omissions as $omission) {
            $this->record('omissions', (array) $omission);
            $this->complete = false;
        }
    }

    public function projectKey(): ?string
    {
        return $this->roots[0] ?? null;
    }

    public function missing(string $path): void
    {
        $this->observed($path, MetadataPresence::Missing);
        $this->record('missing', [$path]);
    }

    public function unreadable(string $path): void
    {
        $this->complete = false;
        $this->observed($path, MetadataPresence::Read);
        $this->record('files', [$path, null, null]);
    }

    public function observed(string $path, MetadataPresence $presence): void
    {
        if (!isset($this->observed[$path])) {
            // Index entry and all five fields, including the later fingerprint slots.
            if (!$this->budget->reserve(6, \strlen($path))) {
                $this->discard();

                return;
            }
            $this->observed[$path] = new MetadataPath($presence);
        } elseif (!$this->observed[$path]->agreesOnPresence($presence)) {
            $this->complete = false;
        }
    }

    public function admitMetadata(string $path, int $length): bool
    {
        $this->observed($path, MetadataPresence::Read);
        if (!isset($this->observed[$path]) || !$this->observed[$path]->admit($this->budget, $length)) {
            $this->discard();

            return false;
        }

        return true;
    }

    public function fingerprint(string $path, int $length, string $digest): void
    {
        if (!isset($this->observed[$path]) || !$this->observed[$path]->agrees($this->budget, $length, $digest)) {
            $this->complete = false;
        }
        $this->record('files', [$path, $length, $digest]);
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
            foreach ($this->pendingAt($root, ['/composer.json', '/composer.lock']) as $path) {
                yield [$path, true];
            }
        }
        foreach ($this->vendors as [$configured, $resolved]) {
            $suffixes = ['/composer/installed.json', '/composer/autoload_classmap.php'];
            foreach ($this->pendingAt($resolved ?? $configured, $suffixes) as $path) {
                yield [$path, $resolved !== null];
            }
        }
    }

    /**
     * @param list<string> $suffixes
     *
     * @return iterable<string>
     */
    private function pendingAt(string $directory, array $suffixes): iterable
    {
        $this->budget->require(1, \strlen($directory));
        $directory = rtrim($directory, '/');
        foreach ($suffixes as $suffix) {
            $this->budget->require(1, \strlen($directory) + \strlen($suffix));
            $path = $directory . $suffix;
            if ($this->observed[$path]->pending ?? true) {
                yield $path;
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
        if (!$this->budget->reserve(1, \strlen($kind)) || !$this->budget->reserveValues($values)) {
            $this->discard();

            return;
        }
        $this->facts[$kind][] = $values;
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
