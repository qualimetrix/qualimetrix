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

        $indexed = (new PatchIndex($this->row, $this->width))->resolve(array_shift($fields));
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
        if ($left?->id === null || $right === null) {
            return null;
        }

        if ($right->id === null) {
            return $this->modeOnly($left, $right);
        }

        $valid = $this->row->score === null ? $left->mode !== $right->mode : $this->row->score === 100;

        return $valid && $left->id === $right->id ? $this->row : null;
    }

    private function modeOnly(DiffSide $left, DiffSide $right): ?DiffRecord
    {
        // description() has consumed exactly the two mode lines; collection must verify the bytes.
        $modes = [$left->mode, $right->mode];
        if ($this->row->status !== 'M' || $this->row->score !== null || !\in_array($modes, [['100644', '100755'], ['100755', '100644']], true)) {
            return null;
        }

        return new DiffRecord('M', null, $left, new DiffSide($right->path, $right->mode, $left->id));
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
