<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RuntimePolicy;

use Closure;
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
     * The exit code and the findings that decided it, from one reading of
     * the findings, so neither can name something the other did not count.
     *
     * @param list<Finding> $findings
     * @param ?Closure(): bool $requiredPolicy Proof from the frozen head population, only on strict requests.
     */
    public function resolve(array $findings, ?ReportCoverage $coverage = null, ?ExitPolicy $policy = null, ?Closure $requiredPolicy = null): RunVerdict
    {
        if (($coverage !== null && !$coverage->executionComplete) || ($requiredPolicy !== null && !$requiredPolicy())) {
            return new RunVerdict(4);
        }

        $policy ??= new ExitPolicy();
        $configurationErrors = array_values(array_filter($findings, $this->isConfigurationError(...)));
        $failing = $policy->failing(array_values(array_filter(
            $findings,
            fn(Finding $finding): bool => !$this->isConfigurationError($finding),
        )));

        return new RunVerdict(
            $configurationErrors === [] ? self::highestExitCode($failing) : Severity::Error->getExitCode(),
            $policy->namesChannels()
                ? [...FailingFindingList::configurationErrors($configurationErrors), ...FailingFindingList::underPolicy($failing)]
                : [],
        );
    }

    /**
     * The lowest threshold is `warning`, so whatever fails the run has a
     * non-zero exit code of its own; the highest one present decides.
     *
     * @param list<Finding> $failing
     */
    private static function highestExitCode(array $failing): int
    {
        return max([0, ...array_map(static fn(Finding $finding): int => $finding->severity->getExitCode(), $failing)]);
    }

    /**
     * Whether the finding reports a configuration error, which fails the run
     * without `fail_on` being asked.
     *
     * The severity assertion is not defensive noise. A configuration error
     * that a report prints as `Info` would be a finding whose displayed
     * weight contradicts what it does to the build, and the producing rule
     * is the only place that can be wrong about it — every configuration-error
     * channel is emitted with `Warning` or `Error` today, and this is what
     * keeps that true.
     */
    private function isConfigurationError(Finding $finding): bool
    {
        if ($this->declarations->declarationFor($finding->channel())?->isConfigurationError() !== true) {
            return false;
        }

        if (!$finding->severity->gatesRun()) {
            throw new LogicException(\sprintf(
                'Channel "%s" declares a configuration error but emitted a finding at severity "info".'
                . ' A configuration error fails the run unconditionally, so reporting it below "warning"'
                . ' would print a weight the finding does not have.',
                $finding->channel()->code,
            ));
        }

        return true;
    }
}
