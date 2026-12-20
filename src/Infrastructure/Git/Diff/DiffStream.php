<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff;

use Qualimetrix\Infrastructure\Git\Diff\Patch\PatchSet;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

/** One stdout stream. The caller separately checks process completion. */
final class DiffStream
{
    private const int FIELD_LIMIT = 65536;
    private readonly RawListing $raw;
    private ?PatchSet $blocks = null;
    private string $partial = '';
    private bool $failed = false;

    public function __construct(
        private readonly bool $patch,
        private readonly bool $collectLines,
        private readonly bool $workingTree = false,
    ) {
        $this->raw = new RawListing();
    }

    public function push(string $chunk): void
    {
        $length = \strlen($chunk);
        for ($offset = 0; !$this->failed && $offset < $length; $offset = $end + 1) {
            $end = strpos($chunk, $this->blocks === null ? "\0" : "\n", $offset);
            $this->append($chunk, $offset, ($end === false ? $length : $end) - $offset);
            if ($end === false || $this->failed) {
                return;
            }

            $this->failed = !$this->consume($this->partial);
            $this->partial = '';
        }
    }

    /** @return list<DiffRecord>|null */
    public function finish(): ?array
    {
        if ($this->failed || $this->partial !== '') {
            return null;
        }

        if ($this->blocks !== null) {
            return $this->blocks->finish();
        }

        $records = $this->raw->finish();

        return $this->patch && $records !== [] ? null : $records;
    }

    private function append(string $chunk, int $offset, int $size): void
    {
        if ($size === 0) {
            return;
        }

        $prefix = $this->partial[0] ?? $chunk[$offset];
        if ($this->blocks?->bodyPrefix($prefix) === true) {
            $this->partial = $prefix;

            return;
        }

        if (\strlen($this->partial) + $size > self::FIELD_LIMIT) {
            $this->failed = true;

            return;
        }

        $this->partial .= substr($chunk, $offset, $size);
    }

    private function consume(string $field): bool
    {
        if ($this->blocks !== null) {
            return $this->blocks->line($field);
        }

        if ($field !== '') {
            return $this->raw->field($field);
        }

        $records = $this->raw->finish();
        if (!$this->patch || $records === null || $records === [] || $this->raw->width === null) {
            return false;
        }

        // Only a working-tree diff may derive a missing destination ID from the patch.
        if (!$this->workingTree && array_any($records, static fn(DiffRecord $row): bool => $row->right !== null && $row->right->id === null)) {
            return false;
        }

        $this->blocks = new PatchSet($records, $this->raw->width, $this->collectLines);

        return true;
    }
}
