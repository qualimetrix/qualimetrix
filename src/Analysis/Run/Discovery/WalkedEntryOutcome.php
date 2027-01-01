<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Discovery\Scope\BeyondRoot;
use Qualimetrix\Analysis\Run\Discovery\Scope\ClassmapOmissions;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\ExcludeBinding\ExcludeSelectorLedger;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use RuntimeException;
use SplFileInfo;

/** Accumulated consequences of already inspected and admitted entries. */
final class WalkedEntryOutcome
{
    /** @var array<string, SplFileInfo> */
    private array $candidates = [];

    /** @var array<string, SkippedEntry> */
    private array $skipped = [];

    /** @var array<string, RelativePath> */
    private array $namedExcluded = [];

    /** @var array<string, RelativePath> */
    private array $missing = [];

    /** @var array<string, RelativePath> */
    private array $unlistableOutside = [];

    /** @var array<string, true> Declared PHP that has no project path. */
    private array $missingBeyondRoot = [];

    /** @var array<string, RelativePath> */
    private array $hiddenOutside = [];

    private ?AbsolutePath $unlistableOutsideRoot = null;

    /** @param (Closure(string, EntryKind, string): void)|null $onSkip */
    public function __construct(private readonly ExcludeSelectorLedger $ledger, private readonly ?Closure $onSkip = null, private readonly ?ClassmapOmissions $classmap = null) {}

    /** @return iterable<string> Walk order without projecting a second unbounded list. */
    public function candidateNames(): iterable
    {
        foreach ($this->candidates as $name => $_) {
            yield $name;
        }
    }

    public function namedExcluded(RelativePath $relative): void
    {
        $this->namedExcluded[$relative->value()] = $relative;
    }

    /** @param non-empty-list<string> $matching */
    public function recordMatched(AbsolutePath $path, EntryKind $kind, RelativePath $relative, array $matching, string $zone): void
    {
        if ($kind === EntryKind::Directory) {
            $this->ledger->hiddenDirectory($relative, $matching);
            if ($zone === 'outside') {
                $this->hiddenOutside[$relative->value()] = $relative;
            }
        } elseif ($zone === 'outside') {
            $this->recordOutsideLeaf($path, $kind, $relative);
        }
    }

    public function recordLeaf(AbsolutePath $path, EntryKind $kind, ?RelativePath $relative, string $zone): void
    {
        if ($kind === EntryKind::StatFailed) {
            $this->unlistable($path, $relative, $zone, $kind);
            return;
        }
        if ($relative === null) {
            $this->recordBeyondRoot($path, $kind, $zone);
            return;
        }
        if ($zone === 'outside') {
            $this->recordOutsideLeaf($path, $kind, $relative);
        } elseif ($zone === 'run') {
            $this->recordRunLeaf($path, $kind, $relative);
        }
    }

    private function recordBeyondRoot(AbsolutePath $path, EntryKind $kind, string $zone): void
    {
        if ($zone === 'run') {
            if ($kind === EntryKind::DirectoryLink) {
                $this->classmap?->pruned(\dirname($path->value()));
            } else {
                $this->classmap?->ignored($path);
            }
        } elseif ($zone === 'outside' && $kind === EntryKind::RegularFile && $this->isPhp($path)) {
            $this->missingBeyondRoot[$path->value()] = true;
        }
    }

    private function recordOutsideLeaf(AbsolutePath $path, EntryKind $kind, RelativePath $relative): void
    {
        if ($kind === EntryKind::RegularFile && $this->isPhp($path)) {
            $this->missing[$relative->value()] = $relative;
        }
    }

    private function recordRunLeaf(AbsolutePath $path, EntryKind $kind, RelativePath $relative): void
    {
        if (!$this->isPhp($path) && $kind !== EntryKind::DirectoryLink) {
            $this->classmap?->ignored($path);
            return;
        }
        if ($kind === EntryKind::RegularFile) {
            $this->candidates[$relative->value()] ??= new SplFileInfo($path->value());
            return;
        }
        if ($kind === EntryKind::DirectoryLink) {
            $this->skip($relative, SkippedEntry::directorySymlink($path, 'Symbolic link to a directory is not traversed'), $kind);
            return;
        }
        $this->skip($relative, $this->skippedLeaf($path, $kind), $kind);
    }

    private function skippedLeaf(AbsolutePath $path, EntryKind $kind): SkippedEntry
    {
        if ($kind === EntryKind::FileLink) {
            return SkippedEntry::fileSymlink($path, 'Symbolic link to a file is not analysed during directory traversal');
        }

        return SkippedEntry::nonRegular($path, 'Discovered entry is not a regular file');
    }

    public function unlistable(AbsolutePath $path, ?RelativePath $relative, string $zone, EntryKind $kind): void
    {
        if ($relative === null) {
            $this->unlistableRoot($path, $zone);
            return;
        }
        $this->ledger->unlistable($relative);
        if ($zone === 'outside') {
            $this->unlistableOutside[$relative->value()] = $relative;
        } elseif ($zone === 'run') {
            $this->skip($relative, $kind === EntryKind::StatFailed
                ? SkippedEntry::unreadableEntry($path, 'Entry cannot be inspected or listed')
                : SkippedEntry::unreadableDirectory($path, 'Entry cannot be inspected or listed'), $kind);
        }
    }

    private function unlistableRoot(AbsolutePath $path, string $zone): void
    {
        if ($zone === 'outside') {
            $this->unlistableOutsideRoot = $path;
            $this->ledger->unlistableRoot();
            return;
        }

        throw new RuntimeException(\sprintf('Project root "%s" cannot be inspected or listed', $path->value()));
    }

    private function skip(RelativePath $relative, SkippedEntry $skip, EntryKind $kind): void
    {
        if (!isset($this->skipped[$relative->value()])) {
            if ($this->onSkip !== null) {
                ($this->onSkip)($relative->value(), $kind, $skip->path->value());
            }
            $this->skipped[$relative->value()] = $skip;
        }
    }

    private function isPhp(AbsolutePath $path): bool
    {
        return str_ends_with($path->value(), '.php');
    }

    /** @qmx-ignore code-smell.boolean-argument -- The booleans publish measured named-file selection and denominator knowledge, not requested behavior. */
    public function result(bool $namedFilesOnly, bool $knownUniverse): WalkedProject
    {
        $facts = new ScopeFacts(
            array_values($this->missing),
            array_values($this->unlistableOutside),
            array_values($this->hiddenOutside),
            $namedFilesOnly,
            beyondRoot: new BeyondRoot($this->unlistableOutsideRoot, \count($this->missingBeyondRoot)),
        );

        return new WalkedProject(
            array_values($this->candidates),
            array_values($this->skipped),
            array_values($this->namedExcluded),
            $this->ledger->verdicts($knownUniverse),
            $facts,
        );
    }
}
