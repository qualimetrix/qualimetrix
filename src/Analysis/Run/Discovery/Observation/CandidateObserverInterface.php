<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use SplFileInfo;

/** Records the published names before header filtering or another path resolution. */
interface CandidateObserverInterface
{
    public function passes(): ?CandidatePasses;

    /** @param array<string, SplFileInfo> $files Winning input by published path. */
    public function candidates(array $files): void;
}
