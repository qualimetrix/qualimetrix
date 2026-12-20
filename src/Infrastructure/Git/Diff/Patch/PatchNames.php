<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

/** Reproduce Git's pinned quoting from the authoritative NUL fields. */
final readonly class PatchNames
{
    public string $header;
    private string $old;
    private string $new;

    public function __construct(DiffRecord $row)
    {
        $a = self::quote('a/' . ($row->left ?? $row->right)?->path);
        $b = self::quote('b/' . ($row->right ?? $row->left)?->path);
        $this->header = "diff --git {$a} {$b}";
        $this->old = $row->left === null ? '/dev/null' : $a;
        $this->new = $row->right === null ? '/dev/null' : $b;
    }

    public static function quote(string $name): string
    {
        $escaped = addcslashes($name, "\000..\037\"\\\177.." . \chr(255));

        return $name === $escaped ? $name : '"' . $escaped . '"';
    }

    /** @param list<string> $fields */
    public function text(array $fields): bool
    {
        return \count($fields) === 2
            && self::matches($fields[0], '--- ' . $this->old)
            && self::matches($fields[1], '+++ ' . $this->new);
    }

    public function binary(): string
    {
        return "Binary files {$this->old} and {$this->new} differ";
    }

    private static function matches(string $field, string $expected): bool
    {
        return $field === $expected || $field === $expected . "\t";
    }
}
