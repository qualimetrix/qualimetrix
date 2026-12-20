<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangedFile;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangeStatus;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

/** Compare repository names before project translation discards outbound renames. */
final class ChangedPaths
{
    /** @var array<string, string> */
    private array $present = [];

    /** @var array<string, true> */
    private array $removed = [];

    /** @var array<string, true> */
    private array $ambiguous = [];

    private function __construct() {}

    /** @param list<NameStatusRecord> $listing */
    public static function listed(array $listing): self
    {
        $paths = new self();
        foreach ($listing as $row) {
            $paths->record($row->status, $row->rawOldPath ?? $row->rawPath, $row->rawPath);
        }

        return $paths;
    }

    private function record(string $status, ?string $old, ?string $new): void
    {
        if (\in_array($status, ['D', 'R'], true) && self::phpPath($old)) {
            $this->removed[$old] = true;
        }
        if ($status === 'D' || !self::phpPath($new)) {
            return;
        }
        if (ChangeStatus::tryFrom($status) === null || isset($this->present[$new])) {
            $this->ambiguous[$new] = true;
        }
        $this->present[$new] = $status;
    }

    /** @phpstan-assert-if-true string $path */
    private static function phpPath(?string $path): bool
    {
        return $path !== null && str_ends_with($path, '.php');
    }

    /** @param list<DiffRecord> $rows */
    public function agreesWith(array $rows): bool
    {
        $other = new self();
        foreach ($rows as $row) {
            $other->record($row->status, $row->left?->path, $row->right?->path);
        }

        return $this->ambiguous === [] && $other->ambiguous === []
            && self::sameSet($this->present, $other->present)
            && self::sameSet(array_diff_key($this->removed, $this->present), array_diff_key($other->removed, $other->present));
    }

    /**
     * @param array<string, true|string> $left
     * @param array<string, true|string> $right
     */
    private static function sameSet(array $left, array $right): bool
    {
        return \count($left) === \count($right) && array_diff_key($left, $right) === [];
    }

    /** @param list<ChangedFile> $files */
    public function forLines(array $files, AbsolutePath $root, AbsolutePath $projectRoot): self
    {
        $names = [];
        foreach ($files as $file) {
            if ($file->isDeleted() || !$file->isPhp()) {
                continue;
            }
            $name = $file->repositoryName($root, $projectRoot);
            if ($name !== null) {
                $names[$name] = !isset($names[$name]);
            }
        }

        $lines = new self();
        $lines->present = array_diff_key(array_intersect_key($this->present, array_filter($names)), $this->ambiguous);

        return $lines;
    }

    public function needsPairing(): bool
    {
        return array_intersect($this->present, ['A', 'R', 'C']) !== [];
    }

    /** @return array<string, string> Repository destination => original status. */
    public function destinations(): array
    {
        return $this->present;
    }

    public function needsVersion(DiffRecord $pair): bool
    {
        $right = $pair->right;

        return $right !== null && $right->id === null && isset($this->present[$right->path])
            && \in_array($right->mode, ['100644', '100755'], true);
    }

    /**
     * @param list<DiffRecord> $pairs
     *
     * @return list<string>|null Null skips the read; empty requests a global patch.
     */
    public function patchPaths(array $pairs): ?array
    {
        if ($this->present === []) {
            return null;
        }
        $names = array_keys($this->present);
        foreach ($pairs as $pair) {
            if ($pair->right !== null && isset($this->present[$pair->right->path]) && $pair->left !== null) {
                $names[] = $pair->left->path;
            }
        }

        $names = array_values(array_unique($names));
        $bytes = 0;
        foreach ($names as $path) {
            $bytes += \strlen($path) + 1 + \PHP_INT_SIZE;
            if ($bytes > 65536) {
                return [];
            }
        }

        return $names;
    }
}
