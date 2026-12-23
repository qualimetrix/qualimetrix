<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

interface InstallObservationInterface
{
    /** After invocation reset and before configuration reads any manifest. */
    public function open(InstallLimits $limits): ?InstallSessionInterface;

    /**
     * Compare a verified snapshot with an independent installation observation.
     * False requires refresh; null means that live inspection was unavailable.
     *
     * @param list<string> $analysedPaths Live absolute paths, never restored paths
     * @param list<array{string, ?string}> $graphQuestions Verified spelling requests
     */
    public function matches(
        string $projectRoot,
        array $analysedPaths,
        InstallEvidence $install,
        array $graphQuestions,
        InstallLimits $limits,
    ): ?bool;
}
