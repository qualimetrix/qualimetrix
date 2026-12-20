<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

final class PatchBlock
{
    /** @var list<string> */
    private array $fields = [];
    private bool $text = false;
    private ?PatchHunks $hunks = null;

    public function __construct(
        public readonly int $offset,
        private readonly bool $collectLines,
    ) {}

    public function bodyPrefix(string $prefix): bool
    {
        return $this->text && $prefix !== '' && str_contains('+- ', $prefix);
    }

    public function line(string $line): bool
    {
        if (str_starts_with($line, '@@')) {
            return $this->beginHunk($line);
        }

        if ($this->text) {
            return $this->hunks?->line($line) ?? ($this->bodyPrefix($line) || $line === '\ No newline at end of file');
        }

        if (\count($this->fields) >= 8) {
            return false;
        }

        $this->fields[] = $line;

        return true;
    }

    public function complete(): bool
    {
        return $this->hunks?->complete() ?? $this->fields !== [];
    }

    public function deletion(): bool
    {
        return str_starts_with($this->fields[0] ?? '', 'deleted file mode ');
    }

    public function resolve(DiffRecord $row, int $width): ?DiffRecord
    {
        $result = (new PatchMetadata($row, $width))->resolve($this->fields, $this->text);
        if ($result === null || !$this->collectLines || $result->right === null) {
            return $result;
        }

        if (!str_starts_with($result->right->mode, '100') || $this->hunks?->fits($result) === false) {
            return $result;
        }

        if ($this->isBinary()) {
            return $result;
        }

        return new DiffRecord($result->status, $result->score, $result->left, $result->right, $this->hunks->intervals ?? []);
    }

    private function isBinary(): bool
    {
        return !$this->text && str_starts_with($this->fields[array_key_last($this->fields)] ?? '', 'Binary files ');
    }

    private function beginHunk(string $line): bool
    {
        $this->text = true;
        if (!$this->collectLines) {
            return true;
        }

        if ($this->hunks !== null && !$this->hunks->complete()) {
            return false;
        }

        $this->hunks ??= new PatchHunks();

        return $this->hunks->begin($line);
    }
}
