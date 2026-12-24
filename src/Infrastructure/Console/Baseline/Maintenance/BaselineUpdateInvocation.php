<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Maintenance;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdateResult;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Infrastructure\Console\Baseline\LoadedBaselineRun;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** The one baseline update action a command line asks for. */
final readonly class BaselineUpdateInvocation
{
    public const string ACCEPT_NEW = 'accept-new';
    public const string RECORD_EXCLUSIONS = 'record-exclusions';
    public const string REMOVE_STALE = 'remove-stale';

    private const string TIGHTEN = 'tighten';

    /** @param list<FindingChannel> $channels */
    private function __construct(private string $action, private array $channels) {}

    /**
     * @param list<string> $acceptedChannels the `--accept-new` values as written
     *
     * @throws ConfigurationRefusal when the options ask for more than one action
     */
    public static function requested(InputInterface $input, array $acceptedChannels): self
    {
        $channels = array_map(static fn(string $code): FindingChannel => new FindingChannel($code), $acceptedChannels);
        $actions = array_keys(array_filter([
            self::ACCEPT_NEW => $channels !== [],
            self::RECORD_EXCLUSIONS => $input->getOption(self::RECORD_EXCLUSIONS) === true,
            self::REMOVE_STALE => $input->getOption(self::REMOVE_STALE) === true,
        ]));
        if (\count($actions) > 1) {
            throw ConfigurationRefusal::aboutCommandLineInput('--' . $actions[0], \sprintf('--%s cannot be combined.', implode(' and --', $actions)));
        }

        return new self($actions[0] ?? self::TIGHTEN, $channels);
    }

    public function recordsExclusions(): bool
    {
        return $this->action === self::RECORD_EXCLUSIONS;
    }

    public function update(BaselineUpdater $updater, LoadedBaselineRun $measured, RunRuleCoverage $ruleCoverage): BaselineUpdateResult
    {
        $context = $measured->context;
        $gaps = $ruleCoverage->classify(array_map(static fn($entry) => $entry->identity, $measured->baseline->entries));

        return match ($this->action) {
            self::ACCEPT_NEW => $updater->acceptNew($measured->baseline, $context->findings(), $this->channels, $context->coverage, $ruleCoverage),
            self::REMOVE_STALE => $updater->updateRemovingStale($measured->baseline, $context->findings(), $context->coverage, $gaps),
            self::RECORD_EXCLUSIONS => $updater->recordExclusions($measured->baseline, $context->findings(), $context->coverage, $gaps),
            default => $updater->update($measured->baseline, $context->findings(), $context->coverage, $gaps),
        };
    }

    /** Whatever the action reports beyond the outcome of each entry. */
    public function summarize(BaselineUpdateResult $result, OutputInterface $output): void
    {
        if ($this->action === self::REMOVE_STALE) {
            StaleRemovalSummary::write($result, $output);
        }
    }
}
