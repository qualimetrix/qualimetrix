<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\ExcludeBinding\ExcludeSelectorLedger;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Uncertain observations disable replay without changing the live walk. */
final class RootCapture
{
    /** @var array<string, string> */
    private array $addresses = [];

    /** @var array<string, bool> */
    private array $links = [];

    /** @var array<string, true> */
    private array $names = [];

    /** @var array<string, string> */
    private array $selected = [];

    private bool $uncertain = false;

    public function __construct(private readonly AbsolutePath $project) {}

    public function isProjectRoot(AbsolutePath $path): bool
    {
        return $this->observe($path) === $this->observe($this->project);
    }

    private function observe(AbsolutePath $path): string
    {
        $input = $path->value();
        $resolved = realpath($input);
        if ($resolved === false) {
            $this->uncertain = true;

            return $input;
        }
        $this->addresses[$input] ??= $resolved;
        if ($this->addresses[$input] !== $resolved) {
            $this->uncertain = true;
        }

        return $resolved;
    }

    public function confirmBase(AbsolutePath $path, EntryKind $kind, ?RelativePath $first, ?RelativePath $second): void
    {
        if ($first?->value() !== $second?->value()) {
            $this->uncertain = true;
        }
        $this->links[$path->value()] = $kind === EntryKind::DirectoryLink || $kind === EntryKind::FileLink;
        if ($kind === EntryKind::FileLink && $first !== null) {
            // A different parent can publish a different name for the very same target.
            $parent = AbsolutePath::fromString(\dirname($path->value()));
            $project = $this->observe($this->project);
            if ($this->observe($parent) !== \dirname(rtrim($project, '/') . '/' . $first->value())) {
                $this->uncertain = true;
            }
        }
    }

    public function requireBase(?RelativePath $base): void
    {
        if ($base === null) {
            $this->uncertain = true;
        }
    }

    /** @param list<array{AbsolutePath, EntryKind, ?RelativePath}> $roots */
    public function finish(array $roots, ExcludeSelectorLedger $ledger, DeclaredRoots $declared): ?SelectionRoots
    {
        if ($this->uncertain || $roots === []) {
            return null;
        }
        $directories = [];
        $files = [];
        foreach ($roots as [$path, $kind, $base]) {
            if ($kind === EntryKind::Directory || $kind === EntryKind::DirectoryLink) {
                $directories[] = $base;
            } elseif ($base === null || !$this->recordFile($path, $base, $kind, $ledger, $files)) {
                return null;
            }
        }
        $project = AbsolutePath::fromString($this->addresses[$this->project->value()]);
        $aliases = new FileAliases($project, $this->names, $this->selected);
        $addresses = new RootAddresses($this->addresses, $this->links);

        return new SelectionRoots($directories, $files, $ledger, $aliases, $addresses, $declared);
    }

    /** @param array<string, true> $files */
    private function recordFile(AbsolutePath $path, RelativePath $base, EntryKind $kind, ExcludeSelectorLedger $ledger, array &$files): bool
    {
        if ($kind === EntryKind::RegularFile) {
            $files[$base->value()] = true;

            return true;
        }
        if ($kind !== EntryKind::FileLink) {
            return false;
        }
        $this->names[$base->value()] = true;
        if (!str_ends_with($base->value(), '.php') || $ledger->matching($base) !== []) {
            return true;
        }
        $name = $base->value();
        $target = $this->addresses[$path->value()];
        $this->selected[$name] ??= $target;

        return $this->selected[$name] === $target;
    }
}
