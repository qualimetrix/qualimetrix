<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;
use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionFilter;

use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionRecord;
use Qualimetrix\Analysis\Finding\Selection\EnablementIndex;
use Qualimetrix\Analysis\Finding\Selection\SelectionCauses;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * One immutable answer to execution, publication and audit selection.
 *
 * @qmx-threshold coupling.cbo 21 -- One enablement decision combines explicit rules, channel choices and selection provenance; its typed inputs belong to that single judgement.
 */
final readonly class RuleEnablement
{
    private EnablementIndex $index;

    /** @param list<EnablementDecision> $decisions */
    public function __construct(array $decisions, private ?SelectionFilter $filter)
    {
        $this->index = new EnablementIndex($decisions);
    }

    /** @return list<EnablementDecision> */
    public function decisions(): array
    {
        return $this->index->all();
    }

    public function filter(): ?SelectionFilter
    {
        return $this->filter;
    }

    public function decisionFor(string $producer): EnablementDecision
    {
        return $this->index->firstForProducer($producer);
    }

    public function isEnabled(string $producer): bool
    {
        return $this->index->enabled($producer);
    }

    public function runs(string $producer): bool
    {
        foreach ($this->index->producerCells($producer) as $decision) {
            if ($decision->live()
                && ($decision->direct || $decision->role !== ChannelSelectionRole::Selectable)) {
                return true;
            }
        }

        return false;
    }

    public function publishes(FindingChannel $channel, ?SymbolLevel $level, ?string $addressedProducer = null): bool
    {
        foreach ($this->index->channelCells($channel, $level) as $decision) {
            if (!$decision->live()) {
                continue;
            }

            if ($decision->direct || $decision->role === ChannelSelectionRole::FilterExempt) {
                return true;
            }

            if ($decision->role === ChannelSelectionRole::FollowsAddressedRule
                && $addressedProducer !== null && $this->index->direct($addressedProducer)) {
                return true;
            }
        }

        return false;
    }

    public function levelActivity(): LevelActivity
    {
        $levels = [];
        foreach ($this->index->all() as $decision) {
            if ($decision->level === null) {
                continue;
            }
            $key = $decision->level->value;
            $levels[$decision->producer][$key] = ($levels[$decision->producer][$key] ?? false) || $decision->live();
        }

        return LevelActivity::fromMap($levels);
    }

    /** @return list<SelectionRecord> */
    public function notRun(): array
    {
        $records = [];
        foreach ($this->index->producers() as $producer) {
            $decisions = $this->index->producerCells($producer);
            if ($this->runs($producer)) {
                continue;
            }
            $filtered = array_any($decisions, static fn(EnablementDecision $decision): bool => $decision->live());
            $reason = $filtered ? 'filtered' : 'disabled';
            [$statement, $writer] = $filtered
                ? SelectionCauses::filter($this->filter)
                : SelectionCauses::authoredCell($decisions[0]);
            $layer = $writer?->origin->describe() ?? 'default';
            $records[] = new SelectionRecord($producer, $reason, $statement, $layer);
        }

        return $records;
    }

    /** Policy identities must name their own declared cell, even when another producer runs. */
    public function policyOmission(string $owner, FindingChannel $channel, SymbolLevel $level): ?string
    {
        $cells = $this->index->channelCells($channel, $level);
        if (!array_any($cells, static fn(EnablementDecision $cell): bool => $cell->producer === $owner)) {
            throw new LogicException("No declared policy cell for $owner / {$channel->code}:{$level->value}.");
        }
        return $this->selectionFor($channel, $level)['cause'];
    }

    public function selectionSuppressor(FindingChannel $channel, ?SymbolLevel $level, ?string $addressedProducer = null): string
    {
        return $this->selectionFor($channel, $level, $addressedProducer)['cause']
            ?? throw new LogicException('A published finding has no selection suppressor.');
    }

    /** @return array{state: 'selected'|'disabled'|'filtered', cause: ?string} */
    public function selectionFor(FindingChannel $channel, ?SymbolLevel $level, ?string $addressedProducer = null): array
    {
        if ($this->publishes($channel, $level, $addressedProducer)) {
            return ['state' => 'selected', 'cause' => null];
        }
        foreach ($this->index->channelCells($channel, $level) as $decision) {
            [$statement, $writer] = $decision->live() ? SelectionCauses::filter($this->filter) : SelectionCauses::authoredCell($decision);
            return [
                'state' => $decision->live() ? 'filtered' : 'disabled',
                'cause' => $statement . ' (' . ($writer?->origin->describe() ?? 'default') . ')',
            ];
        }
        throw new LogicException(\sprintf('No declared selection cell for channel "%s".', $channel->code));
    }

}
