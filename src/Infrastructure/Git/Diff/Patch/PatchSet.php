<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

/** Match complete header bytes; a type change owns two claims at one name. */
final class PatchSet
{
    /** @var array<string, int> */
    private array $headers = [];

    /** @var array<int, array<string, DiffRecord|null>> */
    private array $claims = [];

    private ?PatchBlock $block = null;

    /** @param list<DiffRecord> $records */
    public function __construct(
        private readonly array $records,
        private readonly int $width,
        private readonly bool $collectLines,
    ) {
        foreach ($records as $offset => $row) {
            $header = (new PatchNames($row))->header;
            $this->headers[$header] = isset($this->headers[$header]) ? -1 : $offset;
        }
    }

    public function bodyPrefix(string $prefix): bool
    {
        return $this->block?->bodyPrefix($prefix) ?? false;
    }

    public function line(string $line): bool
    {
        if (!str_starts_with($line, 'diff --git ')) {
            return $this->block?->line($line) ?? false;
        }

        $offset = $this->headers[$line] ?? -1;
        if ($offset < 0 || !$this->commitBlock()) {
            return false;
        }

        $this->block = new PatchBlock($offset, $this->collectLines);

        return true;
    }

    /** @return list<DiffRecord>|null */
    public function finish(): ?array
    {
        if (!$this->commitBlock()) {
            return null;
        }

        $result = [];
        foreach ($this->records as $offset => $row) {
            $claims = $this->claims[$offset] ?? [];
            if (\count($claims) !== ($row->status === 'T' ? 2 : 1)) {
                return null;
            }

            $resolved = $row->status === 'T' ? self::combine($row, $claims) : ($claims['whole'] ?? null);
            $result[] = $resolved ?? $this->unproved($row);
        }

        return $result;
    }

    private function commitBlock(): bool
    {
        $block = $this->block;
        if ($block === null) {
            return true;
        }

        $offset = $block->offset;
        $row = $this->records[$offset];
        $key = 'whole';
        if ($row->status === 'T') {
            $key = $block->deletion() ? 'D' : 'A';
            $row = new DiffRecord($key, null, $key === 'D' ? $row->left : null, $key === 'A' ? $row->right : null);
        }

        if (!$block->complete() || \array_key_exists($key, $this->claims[$offset] ?? [])) {
            return false;
        }

        $this->claims[$offset][$key] = $block->resolve($row, $this->width);
        $this->block = null;

        return true;
    }

    private function unproved(DiffRecord $row): DiffRecord
    {
        $right = $row->right;
        if ($this->collectLines || $right?->id === null) {
            return $row;
        }

        // A newly known raw ID in the second read cannot bypass a contradictory patch.
        return new DiffRecord($row->status, $row->score, $row->left, new DiffSide($right->path, $right->mode, null));
    }

    /** @param array<string, DiffRecord|null> $claims */
    private static function combine(DiffRecord $row, array $claims): ?DiffRecord
    {
        if (!isset($claims['A'], $claims['D'])) {
            return null;
        }

        $creation = $claims['A'];

        return new DiffRecord('T', null, $row->left, $creation->right, $creation->addedLines);
    }
}
