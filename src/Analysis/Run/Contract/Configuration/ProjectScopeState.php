<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;

/** Only covered and a whole-root unknown run may judge whole-project channels. */
enum ProjectScopeState: string
{
    case Covered = 'covered';
    case Narrowed = 'narrowed';
    case Unknown = 'unknown';
    case Unmeasured = 'unmeasured';

    public function coversProjectScope(): bool
    {
        return $this === self::Covered || $this === self::Unknown;
    }

    /**
     * The roster records walk failures and omissions. Without the live manifest,
     * a whole-root selection alone cannot distinguish covered from unknown.
     *
     * @param array<string,mixed> $selection
     * @param array<string,mixed> $judgement
     */
    public function admitsSelection(array $selection, array $judgement): bool
    {
        if ($selection['unlistableOutside'] !== [] || $selection['hiddenOutsideDirectories'] !== [] || $selection['unlistableOutsideRoot'] !== null) {
            return $this === self::Unknown;
        }
        if ($selection['missingByPaths'] !== [] || $selection['missingBeyondRoot'] > 0) {
            return $this === self::Narrowed;
        }
        if (\in_array(ProjectScopeDoor::UnknownUniverse->value, $judgement['selectorDoors'], true)) {
            return $this === self::Unmeasured;
        }

        return $this->coversProjectScope();
    }
}
