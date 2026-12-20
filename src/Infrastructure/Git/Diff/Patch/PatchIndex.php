<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

/** Match a full patch index line against the raw sides and their object format. */
final readonly class PatchIndex
{
    public function __construct(private DiffRecord $row, private int $width) {}

    public function resolve(string $line): ?DiffRecord
    {
        $left = $this->row->left;
        $right = $this->row->right;
        $id = '([a-f0-9]{' . $this->width . '})';
        $pattern = '/^index ' . $id . '\.\.' . $id . '(?: ([0-9]{6}))?$/D';
        if (!\in_array($this->width, [40, 64], true) || preg_match($pattern, $line, $parts) !== 1) {
            return null;
        }

        $zero = str_repeat('0', $this->width);
        if (($parts[3] ?? null) !== $this->row->unchangedMode() || $parts[1] !== ($left->id ?? $zero)) {
            return null;
        }

        if ($right === null) {
            return $parts[2] === $zero ? $this->row : null;
        }

        return $this->withRight($right, $parts[2], $zero);
    }

    private function withRight(DiffSide $side, string $id, string $zero): ?DiffRecord
    {
        if (\in_array($id, [$zero, $this->row->left?->id], true)) {
            return null;
        }

        // Reordering lines can preserve 100% similarity while changing the blob ID.
        if ($side->id !== null && $side->id !== $id) {
            return null;
        }

        $right = new DiffSide($side->path, $side->mode, $id);

        return new DiffRecord($this->row->status, $this->row->score, $this->row->left, $right);
    }
}
