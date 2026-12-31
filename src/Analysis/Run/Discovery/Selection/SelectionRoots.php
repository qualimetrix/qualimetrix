<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Closure;
use Qualimetrix\Analysis\Run\ExcludeBinding\ExcludeSelectorLedger;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Replay named selection for a regular file, even when it no longer exists. */
final readonly class SelectionRoots
{
    /**
     * @param list<RelativePath|null> $directories
     * @param array<string, true> $files
     */
    public function __construct(
        private array $directories,
        private array $files,
        private ExcludeSelectorLedger $ledger,
        private FileAliases $aliases,
        private RootAddresses $addresses,
        public DeclaredRoots $declared,
    ) {}

    /** Retain the immutable route checks without the selector ledger. */
    public function addresses(): RootAddresses
    {
        return $this->addresses;
    }

    /** @param array<string, string|false> $aliases */
    public function confirmedBy(array $aliases): bool
    {
        return $this->aliases->confirmedBy($aliases);
    }

    /** Recheck once before consuming the comparison, independently of admission. */
    public function aliasesMatch(): bool
    {
        return $this->addresses->matches();
    }

    public function admits(RelativePath $file): ?bool
    {
        if (!str_ends_with($file->value(), '.php')) {
            return false;
        }
        if ($this->aliases->shadows($file)) {
            return null;
        }
        if (isset($this->files[$file->value()])) {
            return $this->ledger->matching($file) === [];
        }
        foreach ($this->directories as $base) {
            if ($this->throughDirectory($file, $base)) {
                return true;
            }
        }

        return false;
    }

    private function throughDirectory(RelativePath $file, ?RelativePath $base): bool
    {
        $tail = $base === null ? $file : $file->tryWithoutPrefix($base);
        if ($tail === null || self::builtInFloor($file, $base)) {
            return false;
        }
        if ($base !== null && $this->ledger->matching($base) !== []) {
            return false;
        }
        $entry = $base;
        foreach ($tail->segments() as $segment) {
            $entry = RelativePath::fromString($entry === null ? $segment : $entry->value() . '/' . $segment);
            if ($this->ledger->matching($entry) !== []) {
                return false;
            }
        }

        return true;
    }

    public static function builtInFloor(RelativePath $relative, ?RelativePath $runBase): bool
    {
        $tail = $runBase === null ? $relative : $relative->tryWithoutPrefix($runBase);
        foreach ($tail?->segments() ?? [] as $segment) {
            if (self::reservedName($segment)) {
                return true;
            }
        }

        return false;
    }

    /** @return Closure(string): bool The parent route was visited; check the alternate leaf independently. */
    public static function variantAdmission(AbsolutePath $project, ExcludeSelectorLedger $ledger): Closure
    {
        return static function (string $target) use ($project, $ledger): bool {
            $relative = AbsolutePath::fromString($target)->tryRelativizeTo($project);

            return $relative !== null && !self::builtInFloor($relative, null) && $ledger->matching($relative) === [];
        };
    }

    public static function reservedName(string $name): bool
    {
        return \in_array($name, ['vendor', 'node_modules', '.git'], true);
    }
}
