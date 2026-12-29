<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReasonKind;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Core\Symbol\SymbolLevel;
use UnexpectedValueException;

final class MeasurementSummary
{
    private bool $scope = false;
    private bool $absence = false;
    private int $samples = 0;

    /**
     * @param list<mixed> $row
     * @param array{selection:array<string,mixed>,scope:array<string,mixed>} $roster
     */
    public static function checkScope(array $row, array $roster): void
    {
        $state = \is_string($row[1] ?? null) ? ProjectScopeState::tryFrom($row[1]) : null;
        if ($state === null || !$state->admitsSelection($roster['selection'], $roster['scope'])) {
            throw new UnexpectedValueException('Measured scope contradicts the recorded selection.');
        }
    }

    /** @param list<mixed> $row */
    public function accept(array $row): void
    {
        if (!\is_string($row[1] ?? null)) {
            throw new UnexpectedValueException('Missing measurement detail.');
        }
        if (!$this->scope) {
            $this->scope = $row === ['scope', $row[1]] && ProjectScopeState::tryFrom($row[1]) !== null;
            if (!$this->scope) {
                throw new UnexpectedValueException('Invalid measured scope.');
            }

            return;
        }
        if ($row[0] === 'absence') {
            $this->absence = true;
            $this->samples = 0;
            self::absence($row);

            return;
        }
        if (\count($row) !== 2 || !$this->detail($row[0], $row[1])) {
            throw new UnexpectedValueException('Invalid measurement detail.');
        }
    }

    private function detail(mixed $kind, string $value): bool
    {
        return match ($kind) {
            'reason' => !$this->absence && ProjectScopeReasonKind::tryFrom($value) !== null,
            'missing' => $this->absence && $this->samples === 0 && $value !== '',
            'sample' => $this->absence && ++$this->samples <= 3 && $value !== '',
            default => false,
        };
    }

    /** @param list<mixed> $row */
    private static function absence(array $row): void
    {
        if (\count($row) !== 5 || SymbolLevel::tryFrom($row[1]) === null || !\is_string($row[2])
            || !\is_int($row[3]) || !\is_int($row[4]) || min($row[3], $row[4]) < 0 || max($row[3], $row[4]) === 0) {
            throw new UnexpectedValueException('Invalid computed absence.');
        }
    }

    public function check(mixed $mode, mixed $reason): void
    {
        $valid = match ($mode) {
            'full' => $reason === null,
            'none' => !$this->absence && \is_string($reason) && $reason !== '',
            default => false,
        };
        if (!$this->scope || !$valid) {
            throw new UnexpectedValueException('Invalid measurement mode.');
        }
    }
}
