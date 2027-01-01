<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Discovery\Observation\AssignmentInputs;
use Qualimetrix\Analysis\Run\Observation\RootCheck;

/** Every selected source may affect logical spelling, ancestry or a template witness. */
final readonly class AssignmentVerification
{
    private function __construct(
        private RootCheck $check,
        private RootReconciliation $required,
        private AssignmentInputs $inputs,
    ) {}

    /** @param array<string, SourceOutcome> $observations */
    public static function problem(RootCheck $check, RootReconciliation $required, AnalysisCoverage $coverage, array $observations): ?string
    {
        $inputs = $check->support;
        if ($inputs === null) {
            return 'Assignment evidence was not requested.';
        }
        $problem = $inputs->finalProblem();
        if ($problem !== null) {
            return $problem;
        }
        $verification = new self($check, $required, $inputs);

        $problem = $verification->verify($coverage, $observations);
        if ($problem !== null) {
            $inputs->fail($problem);
        }

        return $problem;
    }

    /** @param array<string, SourceOutcome> $observations */
    private function verify(AnalysisCoverage $coverage, array $observations): ?string
    {
        $passes = $this->inputs->passes;
        $problem = $passes->direction->problem ?? $this->verifyGenerated($coverage);
        foreach ($coverage->analyzedFiles as $path) {
            if ($problem !== null && $passes->direction === null) {
                return $problem;
            }
            if (!$this->stable($path->value()) || !$this->analyzed($path->value(), $observations)) {
                $problem ??= $this->failure($path->value(), 'An analyzed source supporting assignment could not be verified.');
                continue;
            }
            $passes->direction?->verified($path->value());
        }

        return $problem;
    }

    private function verifyGenerated(AnalysisCoverage $coverage): ?string
    {
        if (\count($this->inputs->passes->winners) !== $coverage->analyzedFilesCount() + $coverage->generatedExcludedFilesCount()) {
            return 'Some selected inputs lack a successful terminal observation.';
        }
        foreach ($coverage->generatedExcludedFiles as $path) {
            if (!$this->stable($path->value()) || !$this->generated($path->value())) {
                return $this->failure($path->value(), 'A generated source supporting assignment could not be verified.');
            }
        }

        return null;
    }

    private function stable(string $name): bool
    {
        $passes = $this->inputs->passes;

        return isset($passes->winners[$name]) && !isset($passes->direction->changed[$name]);
    }

    private function failure(string $name, string $fallback): string
    {
        if ($this->inputs->budget->refusal !== null) {
            return 'Assignment source verification: ' . $this->inputs->budget->refusal;
        }

        return $this->required->routes->gaps[$name] ?? $this->required->routes->incomplete ?? $fallback;
    }

    private function generated(string $name): bool
    {
        if (isset($this->inputs->delivered[$name])) {
            return false;
        }
        if (isset($this->check->initial->files[$name])) {
            return ($this->required->files[$name] ?? null) === 'generated';
        }

        return isset($this->inputs->files[$name]) && $this->check->classification($name, $this->inputs->budget) === true;
    }

    /** @param array<string, SourceOutcome> $observations */
    private function analyzed(string $name, array $observations): bool
    {
        if (isset($this->check->initial->files[$name])) {
            return ($this->required->files[$name] ?? null) === 'analyzed';
        }
        $input = $this->inputs->delivered[$name] ?? null;
        if ($input === null) {
            return false;
        }
        $budget = $this->inputs->budget;
        if ($this->check->generated === GeneratedFilePolicy::Exclude && $this->check->classification($name, $budget) !== false) {
            return false;
        }

        return CollectionTerminals::verifiedInput($this->inputs->files[$name], $name, $observations[$input] ?? null, $this->check->generated, $budget);
    }
}
