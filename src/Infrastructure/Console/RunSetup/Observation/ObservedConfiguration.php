<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Observation;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeRequest;
use Symfony\Component\Console\Input\InputInterface;

/**
 * One reset and one successful configuration of the requested invocation.
 *
 * @phpstan-type ProjectionConfirmation Closure(InputInterface, list<string>, list<string>, ?GitScopeRequest, ?string): void
 */
final class ObservedConfiguration
{
    private bool $reset = false;
    private bool $invalid = false;
    private ?RunConfiguration $configured = null;
    private ?ResolvedArchitecturePolicyInterface $policy = null;
    private ?Closure $records = null;
    private ?Closure $installed = null;
    private ?string $fingerprint = null;
    private ?ObservedOptions $options = null;

    private bool $unavailable = false;
    private ?bool $literal = null;
    private ?bool $projectionConfirmed = null;

    public function __construct(private readonly InputInterface $input, private readonly int $entries, private readonly int $bytes) {}

    public function unavailable(): bool
    {
        return $this->unavailable;
    }

    public function reset(): void
    {
        $this->invalid = $this->invalid || $this->reset;
        $this->reset = true;
    }

    public function invalidate(): void
    {
        $this->invalid = true;
    }

    public function bind(ConfigurationDocument $document, RunConfiguration $run, InputInterface $input, ?ResolvedArchitecturePolicyInterface $policy, Closure $records, Closure $installed): void
    {
        if ($policy === null || !$this->reset || $this->configured !== null || $input !== $this->input) {
            $this->invalid = true;

            return;
        }
        $this->configured = $run;
        $this->policy = $policy;
        $this->records = $records;
        $this->installed = $installed;
        $this->fingerprint = $document->observationFingerprint($this->entries, $this->bytes);
        if ($this->fingerprint !== null) {
            try {
                $this->options = ObservedOptions::capture($input, $this->entries, $this->bytes);
            } catch (ConfigurationRefusal) {
                // Only ordinary preflight may report malformed embedded input.
                $this->options = null;
            }
        }
        $this->unavailable = $this->options === null;
    }

    public function measurements(): ?Closure
    {
        return $this->installed !== null && ($this->installed)() === true ? $this->records : null;
    }

    /** @return ProjectionConfirmation */
    public function requestProjectionConfirmation(RunConfiguration $run): Closure
    {
        if ($run !== $this->configured || $this->projectionConfirmed !== null) {
            $this->invalidate();
        }
        $this->projectionConfirmed = false;

        return function (InputInterface $input, array $paths, array $namespaces, ?GitScopeRequest $git, ?string $firstLiteral) use ($run): void {
            if ($this->projectionConfirmed !== false || $input !== $this->input || $git !== null
                || $this->options?->confirms($paths, $namespaces, $firstLiteral) !== true
            ) {
                $this->invalidate();

                return;
            }
            $this->literal = $run->hasLiteralNamespaceSuppression || $firstLiteral !== null;
            $this->projectionConfirmed = true;
        };
    }

    public function matchesPolicy(object $policy): bool
    {
        return $policy instanceof AssignmentCaptureInterface && $this->policy !== null && $policy->usesConfiguration($this->policy);
    }

    /** @return array{string, array{paths: list<string>, namespaces: list<string>}}|null */
    public function identity(RunConfiguration $effective): ?array
    {
        $run = $this->configured;
        $options = $this->options;
        $fingerprint = $this->fingerprint;
        if ($this->invalid || $this->projectionConfirmed === false || $fingerprint === null || $options === null || $options->report
            || $run === null || !self::sameInputs($effective, $run) || !$this->matchesLiteralFlag($effective, $run, $options)
        ) {
            return null;
        }

        return [$fingerprint, $options->suppressions];
    }

    private function matchesLiteralFlag(RunConfiguration $effective, RunConfiguration $run, ObservedOptions $options): bool
    {
        try {
            $this->literal ??= $run->hasLiteralNamespaceSuppression ? true : $options->hasLiteralNamespace();
        } catch (ConfigurationRefusal) {
            // Direct preflight has no ordinary projection to confirm this spelling.
            $this->literal = null;
        }
        if ($this->literal === null) {
            $this->unavailable = true;
            $this->fingerprint = null;

            return false;
        }

        return $effective->hasLiteralNamespaceSuppression === $this->literal;
    }

    private static function sameInputs(RunConfiguration $effective, RunConfiguration $run): bool
    {
        return $effective->sourceVersions === [] && $effective->projectScope === $run->projectScope
            && $effective->projectRoot === $run->projectRoot && $effective->pathExcludes === $run->pathExcludes
            && $effective->authoredPathExcludes === $run->authoredPathExcludes
            && $effective->generatedFilePolicy === $run->generatedFilePolicy && $effective->autoloadDevPolicy === $run->autoloadDevPolicy;
    }
}
