<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract;

use Closure;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

interface FileSetInspectionParticipantInterface
{
    /** @return non-empty-string */
    public static function participantId(): string;

    /** @return non-empty-string */
    public static function producerRuleName(): string;

    public function resetForRun(): void;

    /**
     * @param list<SplFileInfo> $eligibleFiles
     * @param (Closure(string, string): void)|null $observeSource Published path and exact bytes supplying line positions, called during inspection.
     */
    public function inspect(array $eligibleFiles, AbsolutePath $projectRoot, ?Closure $observeSource = null): void;
}
