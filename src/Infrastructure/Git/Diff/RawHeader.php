<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

final readonly class RawHeader
{
    private const string MODE = '(000000|100644|100755|120000|160000)';
    private const string ID = '([0-9a-f]{40}|[0-9a-f]{64})';

    private function __construct(
        private string $oldMode,
        private string $newMode,
        private string $oldId,
        private string $newId,
        private string $status,
        private ?int $score,
    ) {}

    public static function parse(string $field): ?self
    {
        $pattern = '/^:' . self::MODE . ' ' . self::MODE . ' ' . self::ID . ' ' . self::ID . ' ([AMDTRC])([0-9]{3})?$/D';
        if (preg_match($pattern, $field, $parts) !== 1) {
            return null;
        }

        $header = new self($parts[1], $parts[2], $parts[3], $parts[4], $parts[5], isset($parts[6]) ? (int) $parts[6] : null);

        return $header->validSides() && $header->validStatus() ? $header : null;
    }

    public function width(): int
    {
        return \strlen($this->oldId);
    }

    public function pairedNames(): bool
    {
        return $this->status === 'R' || $this->status === 'C';
    }

    public function record(string $first, string $last): DiffRecord
    {
        $id = $this->newId === str_repeat('0', $this->width()) ? null : $this->newId;

        return new DiffRecord(
            $this->status,
            $this->score,
            $this->status === 'A' ? null : new DiffSide($first, $this->oldMode, $this->oldId),
            $this->status === 'D' ? null : new DiffSide($last, $this->newMode, $id),
        );
    }

    private function validSides(): bool
    {
        $zero = str_repeat('0', $this->width());

        return $this->width() === \strlen($this->newId)
            && ($this->oldMode === '000000') === ($this->status === 'A')
            && ($this->oldId === $zero) === ($this->status === 'A')
            && ($this->newMode === '000000') === ($this->status === 'D')
            && ($this->status !== 'D' || $this->newId === $zero);
    }

    private function validStatus(): bool
    {
        if ($this->pairedNames() !== ($this->score !== null) || $this->score > 100) {
            return false;
        }

        $sameType = substr($this->oldMode, 0, 3) === substr($this->newMode, 0, 3);

        return $sameType === \in_array($this->status, ['M', 'R', 'C'], true);
    }
}
