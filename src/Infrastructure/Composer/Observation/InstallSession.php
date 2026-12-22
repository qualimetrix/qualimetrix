<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationAttempts;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

final class InstallSession implements InstallSessionInterface
{
    private ?DeclarationAttempts $controller = null;
    private ?int $matched = null;
    private bool $closed = false;

    private function __clone() {}

    public function __construct(
        private readonly InstallIssuer $issuer,
        private readonly InstallInputs $inputs,
    ) {}

    public function limitExceeded(): bool
    {
        return $this->inputs->proof->budget->limitExceeded;
    }

    public function matchesProject(object $manifest): bool
    {
        return !$this->closed && $this->issuer->matchesProject($this->inputs, $manifest);
    }

    public function attempts(): DeclarationAttemptsInterface
    {
        if ($this->closed || $this->controller !== null) {
            throw new LogicException('An install session may issue one controller.');
        }

        return $this->controller = $this->issuer->issue($this->inputs);
    }

    public function matches(ExternalClassSpellingInterface $spelling, LayerPolicyPreparationInterface $policy): bool
    {
        $this->matched = null;
        if (!$this->current() || $this->controller === null || !$spelling instanceof InstalledExternalClassSpelling
            || !$policy instanceof AssignmentCaptureInterface || !$this->issuer->sharedBy($spelling, $policy)
        ) {
            return false;
        }
        try {
            $this->controller->referenceSource();
        } catch (DeclarationObservationUnavailable) {
            return false;
        }
        $this->matched = $this->controller->retries;

        return true;
    }

    public function reference(): ExternalSupertypeSourceInterface
    {
        if (!$this->current() || $this->controller === null || $this->matched !== $this->controller->retries) {
            throw new ExternalAnswerUnavailable();
        }
        try {
            return new InstallReference($this->controller->referenceSource());
        } catch (DeclarationObservationUnavailable) {
            throw new ExternalAnswerUnavailable();
        }
    }

    public function seal(array $graphQuestions, int $retries): ?InstallEvidence
    {
        try {
            if ($this->controller === null || !$this->accepted($retries)) {
                return null;
            }
            $journal = $this->controller->finish();
            if ($journal === null) {
                return null;
            }
            $proof = $this->inputs->proof;
            $answers = (new RequiredAnswers($proof->budget))->collect($journal['events'], $graphQuestions, $journal['referenceDemands']);
            if ($answers === null) {
                return null;
            }
            $this->issuer->sentinels($this->inputs);

            return $this->current() ? new InstallEvidence(
                $journal['configured'],
                $answers,
                $journal['referenceDemands'],
                $proof->facts(),
                $proof->complete && $retries === 0,
            ) : null;
        } catch (DeclarationObservationUnavailable) {
            return null;
        } finally {
            $this->abort();
        }
    }

    private function accepted(int $retries): bool
    {
        return $this->current() && $this->controller?->retries === $retries && $this->matched === $retries;
    }

    public function abort(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->controller?->abort();
            $this->issuer->release($this->inputs);
        }
    }

    /** @phpstan-impure */
    private function current(): bool
    {
        return !$this->closed && $this->issuer->current($this->inputs);
    }
}
