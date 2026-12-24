<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** @qmx-threshold coupling.instability 0.818182 -- Two producers share the exact graph, collection and certainty gates required by Finding. */
final readonly class ReachPopulation
{
    public const string LIMITS = 'Static dependencies only; DI, reflection, events, string references and out-of-scope tests may be missed.';

    private FindingChannel $channel;
    private ChannelDeclaration $declaration;

    public function __construct(private AnalysisContext $context, private string $producer)
    {
        $this->channel = new FindingChannel($producer);
        $this->declaration = self::declaration($producer);
    }

    public static function declaration(string $producer): ChannelDeclaration
    {
        $channel = new FindingChannel($producer);
        $route = $producer === ArchitectureChannels::FORBIDDEN_REACH;
        $unit = $route ? 'occurrence' : 'declaration';

        return ChannelDeclaration::occurrence(SymbolLevel::Class_)->readingRunEvidence()->withGates(
            new PopulationGate('graph-available', $channel, SymbolLevel::Class_, $unit, new ContextGuard('graphAvailable'), 'The dependency graph is unavailable.', 'invocation'),
            new PopulationGate('reach-prepared', $channel, SymbolLevel::Class_, $unit, new ContextGuard('preparedEvidenceAvailable'), $route
                ? 'Incomplete collection can hide indirect dependencies.'
                : 'Complete collection and at least one proven entry point are required.', 'invocation'),
            new PopulationGate('reach-certain', $channel, SymbolLevel::Class_, $unit, new ContextGuard('reachCertain'), $route
                ? 'An uncertain layer assignment can hide an indirect dependency.'
                : 'Only a possible entry point reaches this declaration.'),
        );
    }

    public function selected(): bool
    {
        if (!$this->context->requiresEvidence($this->producer, $this->channel, SymbolLevel::Class_)) {
            return false;
        }
        if ($this->context->dependencyGraph === null) {
            $this->missing();
            return false;
        }

        return true;
    }

    public function missing(): void
    {
        $this->context->admit($this->producer, $this->channel, SymbolLevel::Class_, PopulationIdentity::invocation($this->producer), $this->declaration, [
            GateInput::context('graphAvailable', $this->context->dependencyGraph !== null),
            GateInput::context('preparedEvidenceAvailable', false),
        ]);
    }

    /** @qmx-ignore code-smell.boolean-argument -- Certainty is a measured gate input recorded for each physical population member. */
    public function admit(PopulationIdentity $identity, bool $certain): bool
    {
        return $this->context->admit($this->producer, $this->channel, SymbolLevel::Class_, $identity, $this->declaration, [
            GateInput::context('graphAvailable', true),
            GateInput::context('preparedEvidenceAvailable', true),
            GateInput::context('reachCertain', $certain),
        ]);
    }
}
