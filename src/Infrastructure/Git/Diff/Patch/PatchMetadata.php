<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

/** Validates the extended headers of a single (possibly one-sided) patch. */
final readonly class PatchMetadata
{
    public function __construct(private DiffRecord $row, private int $width) {}

    /** @param list<string> $fields */
    public function resolve(array $fields, bool $isText): ?DiffRecord
    {
        $expected = $this->description();
        if (array_splice($fields, 0, \count($expected)) !== $expected) {
            return null;
        }

        if ($fields === []) {
            return $isText ? null : $this->unchanged();
        }

        $indexed = $this->index(array_shift($fields));
        if ($indexed === null) {
            return null;
        }

        $names = new PatchNames($indexed);
        if ($isText) {
            return $names->text($fields) ? $indexed : null;
        }

        return $this->withoutHunks($indexed, $names, $fields);
    }

    /** @param list<string> $fields */
    private function withoutHunks(DiffRecord $indexed, PatchNames $names, array $fields): ?DiffRecord
    {
        if ($fields === [$names->binary()]) {
            // A binary marker supplies no independent pair of text labels.
            return $this->row;
        }

        return $fields === [] && self::emptyFile($indexed) ? $indexed : null;
    }

    /** @return list<string> */
    private function description(): array
    {
        $left = $this->row->left;
        $right = $this->row->right;
        if ($left === null) {
            return ['new file mode ' . $right?->mode];
        }

        if ($right === null) {
            return ['deleted file mode ' . $left->mode];
        }

        $fields = $left->mode === $right->mode ? [] : ['old mode ' . $left->mode, 'new mode ' . $right->mode];
        if ($this->row->score !== null) {
            $operation = $this->row->status === 'R' ? 'rename' : 'copy';
            $fields[] = 'similarity index ' . $this->row->score . '%';
            $fields[] = $operation . ' from ' . PatchNames::quote($left->path);
            $fields[] = $operation . ' to ' . PatchNames::quote($right->path);
        }

        return $fields;
    }

    private function unchanged(): ?DiffRecord
    {
        $left = $this->row->left;
        $right = $this->row->right;
        if ($left === null || $right === null || $left->id !== $right->id) {
            return null;
        }

        $valid = $this->row->score === null ? $left->mode !== $right->mode : $this->row->score === 100;

        return $valid ? $this->row : null;
    }

    private function index(string $line): ?DiffRecord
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

    private static function emptyFile(DiffRecord $row): bool
    {
        if (isset($row->left, $row->right)) {
            return false;
        }

        $id = $row->left->id ?? $row->right->id ?? '';

        return $id === hash(\strlen($id) === 40 ? 'sha1' : 'sha256', "blob 0\0");
    }
}
