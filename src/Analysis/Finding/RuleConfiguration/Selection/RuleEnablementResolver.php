<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\RuleConfiguration\Selection;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Finding\Contract\EnablementDecision;
use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;
use Qualimetrix\Analysis\Finding\Contract\ResolvedRuleOptions;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch;
use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress;
use Qualimetrix\Analysis\Finding\Contract\Selection\StatedEnablement;
use Qualimetrix\Analysis\Finding\Selection\AuthoredSelection;
use Qualimetrix\Analysis\Finding\Selection\SelectionRefusals;
use Qualimetrix\Analysis\Finding\Selection\SelectionSpecificity;

/** Resolves authored cell statements, then adds final option activity. */
final readonly class RuleEnablementResolver
{
    public function __construct(
        private ChannelFileScope $fileScope,
    ) {}

    public function decide(ResolvedDocument $document, ChannelUniverseInterface $channels): StatedEnablement
    {
        $diagnostics = AuthoredSelection::diagnostics($document, $channels, $this->unsuppressibleProducers($channels));
        $statements = AuthoredSelection::statements($document);
        $filter = AuthoredSelection::filter($document);
        $cells = [];
        foreach (SelectionSpecificity::addresses($channels) as $address) {
            $applicable = SelectionSpecificity::applicableStatements($address, $statements);
            SelectionRefusals::contradictions($applicable, $address->producer);
            $cells[] = SelectionSpecificity::decision($address, $applicable, $filter);
        }
        return new StatedEnablement($cells, $filter, $diagnostics);
    }

    /**
     * Per run, not per instance: the channel universe differs between runs.
     *
     * @return list<string> producers whose every channel is out of reach of a per-rule suppression
     */
    private function unsuppressibleProducers(ChannelUniverseInterface $channels): array
    {
        return array_values(array_filter(
            $channels->ruleNames(),
            fn(string $producer): bool => $channels->channelsProducedBy($producer) !== [] && !$this->isReachedByRuleSuppression($producer, $channels),
        ));
    }

    private function isReachedByRuleSuppression(string $producer, ChannelUniverseInterface $channels): bool
    {
        foreach ($channels->channelsProducedBy($producer) as $channel) {
            if ($this->fileScope->isFileScoped($channel) && $channels->declarationFor($channel)?->reachedByRuleSuppression !== false) {
                return true;
            }
        }

        return false;
    }

    public function conclude(StatedEnablement $stated, ResolvedRuleOptions $options): RuleEnablement
    {
        $cells = [];
        foreach ($stated->decisions() as $decision) {
            $cells[] = new EnablementDecision(
                new SelectionCellAddress($decision->producer, $decision->channel, $decision->level, $decision->role),
                new AuthoredCellDecision(
                    $decision->on ? CellSwitch::On : CellSwitch::Off,
                    $decision->direct ? CellAdmission::Direct : CellAdmission::Filtered,
                    $decision->decisiveStatements,
                ),
                $options->activityOf($decision->producer, $decision->level),
            );
        }
        $final = new RuleEnablement($cells, $stated->filter());
        SelectionRefusals::conclude($final, $options);
        return $final;
    }

}
