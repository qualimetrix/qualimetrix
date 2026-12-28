<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RuntimePolicy;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedBareNameInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelector;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Severity;

/**
 * The resolved `fail_on` policy: one threshold for every finding, and the
 * thresholds of the channels a selector names. The most exact selector that
 * addresses a finding decides; the general threshold answers for the rest.
 *
 * {@see Severity::Info} is rejected rather than ignored downstream: it is
 * report-only, so a run configured to fail on it would either fail on
 * everything or on nothing, and both readings have been written down as
 * intent by somebody. The configuration engine refuses it against the words
 * {@see ExitPolicySection} declares, with {@see self::INFO_ADVICE}.
 */
final readonly class ExitPolicy
{
    public const string CONFIGURATION_KEY = 'fail_on';

    /** The entry a bare word stands for; no producer or channel carries this name. */
    public const string DEFAULT_ENTRY = 'default';

    public const string NEVER = 'none';

    public const string INFO_ADVICE = 'Severity "info" is report-only and can no longer be a "fail_on" threshold.'
        . ' Remove the invalid threshold. Raise the severity only if "qmx rules" lists a severity option for that rule.';

    /** @var list<array{selector: ChannelSelector, threshold: Severity|false}> */
    private array $selective;

    /**
     * @param Severity|false|null $failOn `false` never fails, `null` is the default (`error`)
     * @param array<string, Severity|false> $bySelector authored selector => its threshold
     */
    public function __construct(public Severity|false|null $failOn = null, array $bySelector = [])
    {
        foreach ([$failOn, ...array_values($bySelector)] as $threshold) {
            if ($threshold instanceof Severity && !$threshold->gatesRun()) {
                throw ConfigurationRefusal::aboutResolvedInput(
                    \sprintf(
                        'Invalid value "%s" for "%s". Allowed values: %s. %s',
                        $threshold->value,
                        self::CONFIGURATION_KEY,
                        implode(', ', self::acceptedWords()),
                        self::INFO_ADVICE,
                    ),
                    self::CONFIGURATION_KEY,
                );
            }
        }
        $selective = [];
        foreach ($bySelector as $written => $threshold) {
            $selective[] = ['selector' => ChannelSelector::of((string) $written), 'threshold' => $threshold];
        }
        $this->selective = $selective;
    }

    /** @return non-empty-list<string> */
    public static function acceptedWords(): array
    {
        $severities = array_filter(Severity::cases(), static fn(Severity $severity): bool => $severity->gatesRun());

        return [self::NEVER, ...array_values(array_map(static fn(Severity $severity): string => $severity->value, $severities))];
    }

    /** @param ChannelUniverseInterface $channels the names a selector may address in this configuration */
    public static function fromResolvedValue(?ResolvedValueInterface $value, ChannelUniverseInterface $channels): self
    {
        if ($value === null) {
            return new self();
        }
        if (!$value instanceof ResolvedMapInterface) {
            throw new LogicException('The configuration engine resolves fail_on to a map.');
        }

        IndependentRefusals::each($value->entries(), static function (ResolvedValueInterface $entry, int|string $name) use ($channels): void {
            if ($name !== self::DEFAULT_ENTRY) {
                self::judgeSelector((string) $name, $entry, $channels);
            }
        });

        $default = null;
        $bySelector = [];
        foreach ($value->entries() as $name => $entry) {
            $name = (string) $name;
            if ($entry instanceof ResolvedBareNameInterface) {
                continue;
            }
            if ($name === self::DEFAULT_ENTRY) {
                $default = self::threshold($entry);
            } else {
                $bySelector[$name] = self::threshold($entry);
            }
        }

        return new self($default, $bySelector);
    }

    /** Whether the policy names channels, so severities alone do not tell which findings fail the run. */
    public function namesChannels(): bool
    {
        return $this->selective !== [];
    }

    /**
     * The findings that fail the run under this policy.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public function failing(array $findings): array
    {
        return array_values(array_filter($findings, $this->fails(...)));
    }

    private function fails(Finding $finding): bool
    {
        $threshold = $this->thresholdFor($finding);

        return match ($finding->severity) {
            Severity::Info => false,
            Severity::Warning => $threshold === Severity::Warning,
            Severity::Error => $threshold !== false,
        };
    }

    private function thresholdFor(Finding $finding): Severity|false
    {
        $decisive = [0, 0];
        $threshold = $this->failOn ?? Severity::Error;
        foreach ($this->selective as ['selector' => $selector, 'threshold' => $candidate]) {
            $specificity = $selector->specificityFor($finding->ruleName, $finding->channel(), $finding->level());
            if ($specificity !== null && [$specificity, $selector->nameLength()] > $decisive) {
                $decisive = [$specificity, $selector->nameLength()];
                $threshold = $candidate;
            }
        }

        return $threshold;
    }

    private static function judgeSelector(string $written, ResolvedValueInterface $entry, ChannelUniverseInterface $channels): void
    {
        $problem = ChannelSelector::problemWith($written, $channels);
        if ($problem !== null) {
            $entry->refuse($problem);
        }
        if (ChannelSelector::of($written)->addressesOnlyConfigurationErrors($channels)) {
            $entry->refuse(\sprintf(
                'Selector "%s" under "%s" addresses only configuration errors, which always fail the run. Remove the entry.',
                $written,
                self::CONFIGURATION_KEY,
            ));
        }
    }

    private static function threshold(ResolvedValueInterface $entry): Severity|false
    {
        $word = $entry->plain();
        if ($word === self::NEVER) {
            return false;
        }

        $severity = \is_string($word) ? Severity::tryFrom($word) : null;
        if ($severity?->gatesRun() !== true) {
            throw new LogicException('The configuration engine admits only a declared word as fail_on.');
        }

        return $severity;
    }
}
