<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;

interface InstallObservationInterface
{
    /**
     * After invocation reset and before configuration reads any manifest.
     *
     * @param (Closure(FileIdentity): void)|null $protect Register live file identities before consumption.
     */
    public function open(InstallLimits $limits, ?Closure $protect = null): ?InstallSessionInterface;

    /**
     * Compare a verified snapshot with an independent installation observation.
     * False requires refresh; null means that live inspection was unavailable.
     *
     * @param list<string> $analysedPaths Live absolute paths, never restored paths
     * @param list<array{string, ?string}> $graphQuestions Verified spelling requests
     * @param (Closure(FileIdentity): void)|null $protect Register live file identities before consumption.
     */
    public function matches(
        string $projectRoot,
        array $analysedPaths,
        InstallEvidence $install,
        array $graphQuestions,
        InstallLimits $limits,
        ?Closure $protect = null,
    ): ?bool;
}
