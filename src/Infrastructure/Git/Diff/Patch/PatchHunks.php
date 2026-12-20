<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;

final class PatchHunks
{
    private const string RANGE = '(0|[1-9][0-9]{0,18})(?:,(0|[1-9][0-9]{0,18}))?';
    private readonly HunkCursor $old;
    private readonly HunkCursor $new;
    private ?string $previous = null;
    private bool $changed = false;

    /** @var list<array{int, int}> */
    public private(set) array $intervals = [];

    public function __construct()
    {
        $this->old = new HunkCursor();
        $this->new = new HunkCursor();
    }

    public function begin(string $line): bool
    {
        $pattern = '/^@@ -' . self::RANGE . ' \+' . self::RANGE . ' @@(?: .*)?$/D';
        if (preg_match($pattern, $line, $parts) !== 1) {
            return false;
        }

        foreach (\array_slice($parts, 1) as $number) {
            if ($number !== '' && (string) (int) $number !== $number) {
                return false;
            }
        }

        $this->previous = null;
        $this->changed = false;
        $gap = $this->old->begin($parts[1], $parts[2]);

        return $gap !== null && $this->new->begin($parts[3], $parts[4] ?? '') === $gap;
    }

    public function line(string $line): bool
    {
        if ($line === '\ No newline at end of file') {
            return $this->notice();
        }

        $this->previous = $line;
        $this->changed = $this->changed || $line !== ' ';

        return match ($line) {
            '-' => $this->old->advance(),
            '+' => $this->new->advance() && $this->mark(),
            ' ' => $this->old->advance() && $this->new->advance(),
            default => false,
        };
    }

    public function complete(): bool
    {
        return $this->changed && $this->old->remaining === 0 && $this->new->remaining === 0;
    }

    public function fits(DiffRecord $record): bool
    {
        return ($record->left !== null || $this->old->position === 0)
            && ($record->right !== null || $this->new->position === 0);
    }

    private function notice(): bool
    {
        $previous = $this->previous;
        $this->previous = null;

        return $previous !== null
            && ($previous === '+' || $this->old->close())
            && ($previous === '-' || $this->new->close());
    }

    private function mark(): bool
    {
        $position = $this->new->position;
        $last = array_key_last($this->intervals);
        if ($last !== null && $this->intervals[$last][1] === $position - 1) {
            $this->intervals[$last][1] = $position;
        } else {
            $this->intervals[] = [$position, $position];
        }

        return true;
    }
}
