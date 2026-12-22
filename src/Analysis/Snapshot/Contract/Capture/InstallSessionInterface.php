<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;

/** One invocation, including any rejected collection attempts. */
interface InstallSessionInterface
{
    /** Latched across closure, independently of a missing or superseded binding. */
    public function limitExceeded(): bool;

    /** Compare only the identity of the measured manifest against this invocation's snapshot. */
    public function matchesProject(object $manifest): bool;

    public function attempts(): DeclarationAttemptsInterface;

    public function matches(ExternalClassSpellingInterface $spelling, LayerPolicyPreparationInterface $policy): bool;

    public function reference(): ExternalSupertypeSourceInterface;

    /**
     * Revoke the reference source and retain only the demanded answers.
     *
     * @param list<array{string, ?string}> $graphQuestions
     */
    public function seal(array $graphQuestions, int $retries): ?InstallEvidence;

    /** Safe after an unsuccessful start, a failed analysis or a successful seal. */
    public function abort(): void;
}
