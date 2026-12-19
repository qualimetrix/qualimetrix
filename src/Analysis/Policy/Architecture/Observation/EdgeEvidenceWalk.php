<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Collects dependency-edge layer evidence from one prepared run.
 *
 * @qmx-threshold coupling.instability 0.882354 -- The policy walk joins graph, assignment and population evidence for its owning collector; its few callers are intentional.
 */
final readonly class EdgeEvidenceWalk
{
    /** @var list<array{FindingChannel, ChannelDeclaration}> */
    private array $declarations;

    public function __construct(
        private ViewSet $views,
        private AnalysisContext $context,
    ) {
        $this->declarations = array_map(
            static fn(string $producer): array => [new FindingChannel($producer), self::channelDeclaration($producer)],
            [ArchitectureChannels::PRODUCER_RULE_NAME, ArchitectureChannels::INTERNAL_ACCESS],
        );
    }

    /** @return list<PopulationGate> */
    public static function populationGates(string $producer = ArchitectureChannels::PRODUCER_RULE_NAME): array
    {
        $channel = new FindingChannel($producer);
        return [
            new PopulationGate('graph-available', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('graphAvailable'), 'The dependency graph is unavailable.', 'invocation'),
            new PopulationGate('source-assigned', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('edgeSourceAssigned'), 'The source has no assigned layer.'),
            new PopulationGate('target-assigned', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('edgeTargetAssigned'), 'The target has no assigned layer.'),
        ];
    }

    public static function channelDeclaration(string $producer = ArchitectureChannels::PRODUCER_RULE_NAME): ChannelDeclaration
    {
        return ChannelDeclaration::occurrence(SymbolLevel::Class_)->readingRunEvidence()->withGates(
            new PopulationGate('prepared-evidence', new FindingChannel($producer), SymbolLevel::Class_, 'dependency-edge', new ContextGuard('preparedEvidenceAvailable'), 'Prepared layer evidence is unavailable.', 'invocation'),
            ...self::populationGates($producer),
        );
    }

    /** @return array<string, EdgeWalkEvidence> */
    public function collect(): array
    {
        $tallies = [];
        foreach ($this->views->all() as $view) {
            $tallies[$view->name()] = new EdgeEvidenceTally($view);
        }
        if ($tallies === []) {
            foreach ($this->declarations as [$channel, $declaration]) {
                $this->context->admit($channel->code, $channel, SymbolLevel::Class_, PopulationIdentity::invocation($channel->code), $declaration, [
                    GateInput::context('preparedEvidenceAvailable', false),
                ]);
            }
            return [];
        }

        $graph = $this->context->dependencyGraph;
        if ($graph === null) {
            $this->missingGraph();
        } else {
            foreach ($graph->getAllDependencies() as $dependency) {
                foreach ($tallies as $name => $tally) {
                    [$from, $to] = $tally->endpoints($dependency);
                    $this->judge($name, $tally, $dependency, $from, $to);
                }
            }
        }

        return array_map(static fn(EdgeEvidenceTally $tally): EdgeWalkEvidence => $tally->evidence(), $tallies);
    }

    private function missingGraph(): void
    {
        foreach ($this->declarations as [$channel, $declaration]) {
            $this->context->admit($channel->code, $channel, SymbolLevel::Class_, PopulationIdentity::invocation($channel->code), $declaration, [
                GateInput::context('preparedEvidenceAvailable', true),
                GateInput::context('graphAvailable', false),
            ]);
        }
    }

    private function judge(
        string $view,
        EdgeEvidenceTally $tally,
        Dependency $dependency,
        ?LayerMatch $from,
        ?LayerMatch $to,
    ): void {
        $identity = PopulationIdentity::selector(json_encode([
            $view,
            $dependency->sourceLogical()->toCanonical(),
            $dependency->targetLogical()->toCanonical(),
            $dependency->type->value,
        ], \JSON_THROW_ON_ERROR), 'dependency-edge');
        $inputs = [
            GateInput::context('preparedEvidenceAvailable', true),
            GateInput::context('graphAvailable', true),
            GateInput::context('edgeSourceAssigned', $from !== null),
            GateInput::context('edgeTargetAssigned', $to !== null),
        ];
        $admitted = [];
        foreach ($this->declarations as [$channel, $declaration]) {
            $admitted[$channel->code] = $this->context->admit($channel->code, $channel, SymbolLevel::Class_, $identity, $declaration, $inputs);
        }
        if ($from !== null && $to !== null) {
            $tally->judge($dependency, $from, $to, $admitted);
        }
    }
}
