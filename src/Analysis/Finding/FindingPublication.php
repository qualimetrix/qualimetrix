<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionTrace;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;

/**
 * Projects produced findings through the existing exclusion ledger and selection.
 *
 * @qmx-threshold coupling.instability 0.857144 -- Publication joins rule selection, exclusion, population and snapshot vocabulary for its executor and external readers; the small incoming population understates those distinct uses, and this ceiling keeps another outgoing dependency visible.
 */
final readonly class FindingPublication implements RulePublicationInterface
{
    private FindingExclusionLedger $exclusions;

    public function __construct(
        public RuleConfigurationInterface $ruleConfiguration,
        private RuleMaterialization $materialization,
    ) {
        $this->exclusions = new FindingExclusionLedger($ruleConfiguration);
    }

    public function populationSession(RuleEnablement $enablement, ?string $restrictToProducer): PopulationSession
    {
        return new PopulationSession((new ChannelPublication($enablement))->publishes(...), $restrictToProducer);
    }

    public function begin(): void
    {
        $this->exclusions->begin();
    }

    public function prepareSnapshot(): void
    {
        $this->materialization->begin($this->ruleConfiguration->resolvedOptions());
    }

    /**
     * @param list<Finding> $produced
     * @param list<Finding> $published
     * @param list<array{finding: Finding, suppressor: string}> $removed
     * @param array<string, Contract\Threshold\NamespaceDecision> $decisions
     */
    public function complete(
        array $produced,
        array $published,
        LevelActivity $levelActivity,
        array $removed,
        RuleEnablement $enablement,
        array $decisions = [],
    ): RuleExecutionResult {
        return new RuleExecutionResult(
            $produced,
            $published,
            $this->exclusions->stats(),
            $levelActivity,
            new SelectionTrace($removed, $enablement->notRun(), $decisions),
        );
    }

    /**
     * @param list<Finding> $findings
     * @param list<array{finding: Finding, suppressor: string}> $removed
     *
     * @return list<Finding>
     */
    public function published(
        string $ruleName,
        array $findings,
        RuleEnablement $enablement,
        ?string $restrictToProducer,
        array &$removed,
    ): array {
        $kept = [];

        foreach ($findings as $finding) {
            $producer = $this->producerOf($finding, $ruleName);
            $this->assertAddressedProducer($finding);

            if (!$this->survivesRuleSuppression($producer, $finding)) {
                continue;
            }

            $enabled = $enablement->publishes($finding->channel(), $finding->level(), $finding->addressedProducer)
                && ($restrictToProducer === null || $producer === $restrictToProducer);

            if ($enabled) {
                $kept[] = $finding;
            } else {
                $removed[] = [
                    'finding' => $finding,
                    'suppressor' => $restrictToProducer !== null && $producer !== $restrictToProducer
                        ? \sprintf('restricted to producer "%s"', $restrictToProducer)
                        : $enablement->selectionSuppressor($finding->channel(), $finding->level(), $finding->addressedProducer),
                ];
            }
        }

        return $kept;
    }

    /**
     * Late findings obey selection without changing the execution ledger.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public function publishable(array $findings): array
    {
        $enablement = $this->readyEnablement();
        $kept = [];
        foreach ($findings as $finding) {
            // The producer lookup also refuses a static/computed channel name collision.
            $this->producerOf($finding, $finding->ruleName);
            $this->assertAddressedProducer($finding);
            if ($enablement->publishes($finding->channel(), $finding->level(), $finding->addressedProducer)) {
                $kept[] = $finding;
            }
        }

        return $kept;
    }

    public function publication(): ChannelPublication
    {
        return new ChannelPublication($this->readyEnablement());
    }

    public function namespaceLimitHeads(): array
    {
        $options = $this->ruleConfiguration->resolvedOptions();
        $heads = [];
        foreach ($this->publication()->projectProducers() as $producer) {
            array_push($heads, ...$options->namespaceLimitHeads($producer));
        }
        return array_values(array_unique($heads));
    }

    public function levelActivity(): LevelActivity
    {
        $this->prepareSnapshot();

        return $this->readyEnablement()->levelActivity();
    }

    public function enablement(): ?RuleEnablement
    {
        return $this->ruleConfiguration->enablement();
    }

    public function readyEnablement(): RuleEnablement
    {
        return $this->enablement()
            ?? throw new LogicException('Rule enablement is unavailable before analysis preflight.');
    }

    /** The final universe identifies hosted channels; undeclared codes retain the instance name. */
    private function producerOf(Finding $finding, string $ruleName): string
    {
        return $this->ruleConfiguration->channelUniverse()->producerOf($finding->channel()->code) ?? $ruleName;
    }

    /**
     * A configuration error says the tool cannot do what was asked, so no
     * suppression removes it, only selection. The report projection holds the
     * same promise for every filter that runs later.
     */
    private function survivesRuleSuppression(string $producer, Finding $finding): bool
    {
        $declaration = $this->ruleConfiguration->channelUniverse()->declarationFor($finding->channel());
        if ($declaration?->reachedByRuleSuppression !== false) {
            return $this->exclusions->keeps($producer, $finding);
        }
        if (!$declaration->isConfigurationError()) {
            throw new LogicException(\sprintf('Channel "%s" is declared as assembled after rule execution.', $finding->channel()->code));
        }

        return true;
    }

    private function assertAddressedProducer(Finding $finding): void
    {
        $channels = $this->ruleConfiguration->channelUniverse();
        $role = $channels->declarationFor($finding->channel())?->selectionRole;
        if ($finding->addressedProducer === null) {
            return;
        }
        if ($role !== ChannelSelectionRole::FollowsAddressedRule || !$channels->hasRule($finding->addressedProducer)) {
            throw new LogicException(\sprintf('Channel "%s" cannot address producer "%s".', $finding->channel()->code, $finding->addressedProducer));
        }
    }
}
