<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Core\Path\AbsolutePath;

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
     * @param list<AbsolutePath> $paths
     * @param list<string> $uncovered
     */
    public function narrowed(ProjectScopeUniverse $universe, array $paths, array $uncovered): self
    {
        return match (true) {
            $this === self::Covered && $uncovered !== [] => self::Narrowed,
            $this === self::Unknown && !$universe->containsProjectRoot($paths) => self::Unmeasured,
            default => $this,
        };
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
