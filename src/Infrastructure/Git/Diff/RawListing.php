<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

final class RawListing
{
    private ?RawHeader $header = null;
    private ?string $first = null;
    public private(set) ?int $width = null;

    /** @var array<string, true> */
    private array $sources = [];

    /** @var array<string, true> */
    private array $targets = [];

    /** @var list<DiffRecord> */
    private array $records = [];

    public function field(string $field): bool
    {
        if ($this->header === null) {
            return $this->beginRecord($field);
        }

        if (preg_match('~(?:^|/)\.{0,2}(?:/|$)~D', $field) !== 0 || $this->first === $field) {
            return false;
        }

        if ($this->header->pairedNames() && $this->first === null) {
            $this->first = $field;

            return true;
        }

        $record = $this->header->record($this->first ?? $field, $field);
        $this->first = null;
        $this->header = null;
        $this->records[] = $record;

        return $this->unique($record);
    }

    /** @return list<DiffRecord>|null */
    public function finish(): ?array
    {
        return $this->header === null ? $this->records : null;
    }

    private function beginRecord(string $field): bool
    {
        $this->header = RawHeader::parse($field);
        if ($this->header === null) {
            return false;
        }

        $this->width ??= $this->header->width();

        return $this->width === $this->header->width();
    }

    private function unique(DiffRecord $record): bool
    {
        if ($record->left !== null && $record->status !== 'C') {
            $name = $record->left->path;
            if (isset($this->sources[$name])) {
                return false;
            }

            $this->sources[$name] = true;
        }

        if ($record->right !== null) {
            $name = $record->right->path;
            if (isset($this->targets[$name])) {
                return false;
            }

            $this->targets[$name] = true;
        }

        return true;
    }
}
