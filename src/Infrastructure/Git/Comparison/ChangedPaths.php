<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Qualimetrix\Infrastructure\Git\ChangeListing\ChangeStatus;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

/** Compare repository names before project translation discards outbound renames. */
final class ChangedPaths
{
    /** @var array<string, true> */
    private array $present = [];

    /** @var array<string, true> */
    private array $removed = [];

    private bool $ambiguous = false;
    private bool $needsRenameDetection = false;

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
            $this->ambiguous = true;
        }
        $this->present[$new] = true;
        if (\in_array($status, ['A', 'R', 'C'], true)) {
            $this->needsRenameDetection = true;
        }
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

        return !$this->ambiguous && !$other->ambiguous
            && self::sameSet($this->present, $other->present)
            && self::sameSet(array_diff_key($this->removed, $this->present), array_diff_key($other->removed, $other->present));
    }

    /**
     * @param array<string, true> $left
     * @param array<string, true> $right
     */
    private static function sameSet(array $left, array $right): bool
    {
        return \count($left) === \count($right) && array_diff_key($left, $right) === [];
    }

    public function includes(string $path): bool
    {
        return isset($this->present[$path]);
    }

    /** @return list<string>|null Null skips the read; empty requests global rename detection. */
    public function patchPaths(): ?array
    {
        if ($this->present === []) {
            return null;
        }
        if ($this->needsRenameDetection) {
            return [];
        }

        $bytes = 0;
        foreach ($this->present as $path => $_) {
            $bytes += \strlen($path) + 1 + \PHP_INT_SIZE;
            if ($bytes > 65536) {
                return [];
            }
        }

        return array_keys($this->present);
    }
}
