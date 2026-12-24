<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RuntimePolicy;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Reporting\Coverage\ReportCoverage;

/**
 * Determines process exit code based on finding severities and failOn configuration.
 *
 * Default (null): only errors cause non-zero exit code (same as `fail_on: error`).
 * - `fail_on: warning` — Warning and Error fail; Info-only is exit 0.
 * - `fail_on: error` (default) — only Error fails; Info and Warning are exit 0.
 * - `fail_on: none` — never fail on findings.
 * - a map — {@see ExitPolicy} finds the threshold of each finding's channel.
 *
 * {@see Severity::Info} is not a possible threshold ({@see ExitPolicy}
 * rejects it) and no threshold reaches down to it, so Info findings never
 * decide the exit code here. That is what makes `severity: info` on a rule a
 * report-only declaration rather than a threshold set out of reach.
 *
 * Two things bypass that comparison entirely, and both do so because they
 * are not judgements about code quality that a user is entitled to filter
 * out: an incomplete run (exit 4), and a finding on a channel declared by a
 * {@see \Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface}. The second is the tool
 * saying "I cannot do what you asked" — routing it through `fail_on` would
 * mean the default `fail_on: error` decides whether a broken configuration
 * is worth mentioning, and a `fail_on: none` could switch it off completely.
 */
final class ExitCodeResolver
{
    public function __construct(
        private readonly ChannelDeclarationRegistryInterface $declarations,
    ) {}

    /**
     * Determines exit code based on finding severity and failOn configuration.
     *
     * @param list<Finding> $findings
     */
    public function resolve(array $findings, ?ReportCoverage $coverage = null, ?ExitPolicy $policy = null): int
    {
        if ($coverage !== null && !$coverage->executionComplete) {
            return 4;
        }

        if ($this->hasConfigurationError($findings)) {
            return Severity::Error->getExitCode();
        }

        // The lowest threshold is `warning`, so whatever fails the run has a
        // non-zero exit code of its own; the highest one present decides.
        $exitCode = 0;
        foreach (($policy ?? new ExitPolicy())->failing($findings) as $finding) {
            $exitCode = max($exitCode, $finding->severity->getExitCode());
        }

        return $exitCode;
    }

    /**
     * Whether any finding reports a configuration error — checked before
     * `fail_on` is read at all.
     *
     * The severity assertion is not defensive noise. A configuration error
     * that a report prints as `Info` would be a finding whose displayed
     * weight contradicts what it does to the build, and the producing rule
     * is the only place that can be wrong about it — every configuration-error
     * channel is emitted with `Warning` or `Error` today, and this is what
     * keeps that true.
     *
     * @param list<Finding> $findings
     */
    private function hasConfigurationError(array $findings): bool
    {
        $found = false;

        foreach ($findings as $finding) {
            $declaration = $this->declarations->declarationFor($finding->channel());

            if ($declaration === null || !$declaration->isConfigurationError()) {
                continue;
            }

            if ($finding->severity === Severity::Info) {
                throw new LogicException(\sprintf(
                    'Channel "%s" declares a configuration error but emitted a finding at severity "info".'
                    . ' A configuration error fails the run unconditionally, so reporting it below "warning"'
                    . ' would print a weight the finding does not have.',
                    $finding->channel()->code,
                ));
            }

            $found = true;
        }

        return $found;
    }
}
