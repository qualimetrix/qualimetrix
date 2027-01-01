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
use Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse\DirectionWalk;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Collects dependency-edge layer evidence from one prepared run.
 *
 * @qmx-threshold coupling.instability 0.888889 -- The policy walk joins graph, assignment and population evidence for its owning collector and retains the original sites for late direction checks.
 */
final readonly class EdgeEvidenceWalk
{
    /** @var array<string, array{FindingChannel, ChannelDeclaration}> */
    private array $declarations;

    /** @param list<string> $enabled */
    public function __construct(
        private ViewSet $views,
        private AnalysisContext $context,
        array $enabled = [ArchitectureChannels::PRODUCER_RULE_NAME, ArchitectureChannels::INTERNAL_ACCESS, ArchitectureChannels::CONTRACT_LEAK, ArchitectureChannels::GROUP_CYCLE],
    ) {
        $declarations = [];
        foreach ($enabled as $producer) {
            if ($producer === ArchitectureChannels::CONTRACT_LEAK && !array_any($views->all(), static fn($view): bool => $view->hasEncapsulation)) {
                continue;
            }
            if ($producer === ArchitectureChannels::GROUP_CYCLE && !array_any($views->all(), static fn($view): bool => $view->needsAllowedCycleCheck())) {
                continue;
            }
            $channel = new FindingChannel($producer);
            if ($context->requiresEvidence($producer, $channel, SymbolLevel::Class_)) {
                $declarations[$producer] = [$channel, self::channelDeclaration($producer)];
            }
        }
        $this->declarations = $declarations;
    }

    /** @return list<PopulationGate> */
    public static function populationGates(string $producer = ArchitectureChannels::PRODUCER_RULE_NAME): array
    {
        $channel = new FindingChannel($producer);
        return [
            new PopulationGate('graph-available', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('graphAvailable'), 'The dependency graph is unavailable.', 'invocation'),
            ...(\in_array($producer, ArchitectureChannels::RETURN_PATH_CHANNELS, true) ? [
                new PopulationGate('assignments-certain', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('edgeAssignmentsCertain'), 'An uncertain layer assignment can hide a return path.'),
            ] : []),
            new PopulationGate('source-assigned', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('edgeSourceAssigned'), 'The source has no assigned layer.'),
            new PopulationGate('target-assigned', $channel, SymbolLevel::Class_, 'dependency-edge', new ContextGuard('edgeTargetAssigned'), 'The target has no assigned layer.'),
        ];
    }

    public static function channelDeclaration(string $producer = ArchitectureChannels::PRODUCER_RULE_NAME): ChannelDeclaration
    {
        return ChannelDeclaration::occurrence(SymbolLevel::Class_)->readingRunEvidence()->withGates(
            ...self::populationGates($producer),
        );
    }

    /** @return array<string, EdgeWalkEvidence> */
    public function collect(?DirectionWalk $directions = null): array
    {
        $tallies = [];
        foreach ($this->views->all() as $view) {
            $tallies[$view->name()] = new EdgeEvidenceTally($view, array_keys($this->declarations));
        }
        if ($tallies === []) {
            return [];
        }

        $graph = $this->context->dependencyGraph;
        if ($graph === null) {
            $this->missingGraph();
        } else {
            $this->observe($graph->getAllDependencies(), $tallies, $directions);
        }

        return array_map(static fn(EdgeEvidenceTally $tally): EdgeWalkEvidence => $tally->evidence(), $tallies);
    }

    /**
     * @param array<Dependency> $dependencies
     * @param array<string, EdgeEvidenceTally> $tallies
     */
    private function observe(array $dependencies, array $tallies, ?DirectionWalk $directions): void
    {
        foreach ($dependencies as $dependency) {
            foreach ($tallies as $name => $tally) {
                [$from, $to] = $tally->endpoints($dependency);
                if ($this->declarations !== []) {
                    $this->judge($name, $tally, $dependency, $from, $to);
                }
            }
        }
        if ($directions !== null) {
            $directions->retain($dependencies);
            foreach ($directions->questions as $name => $_) {
                $directions->endpoints($name, $tallies[$name]->assignments());
            }
        }
    }

    private function missingGraph(): void
    {
        foreach ($this->declarations as [$channel, $declaration]) {
            $this->context->admit($channel->code, $channel, SymbolLevel::Class_, PopulationIdentity::invocation($channel->code), $declaration, [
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
            GateInput::context('graphAvailable', true),
            GateInput::context('edgeSourceAssigned', $from !== null),
            GateInput::context('edgeTargetAssigned', $to !== null),
        ];
        $certain = $tally->transitionDecided($dependency, $from, $to);
        $admitted = $this->admissions($view, $tally, $identity, $inputs, $certain);
        if ($from === null || $to === null) {
            return;
        }
        if ($from->layerName === $to->layerName) {
            if ($admitted[ArchitectureChannels::CONTRACT_LEAK] ?? false) {
                $tally->recordLeak(new LayerEdge($dependency, $from, $to, false));
            }

            return;
        }
        $marked = $this->views->get($view)->policy()->allowsReturn($from->layerName, $to->layerName, $dependency->type);
        $tally->judge(new LayerEdge($dependency, $from, $to, $certain && !$marked), $admitted);
    }

    /**
     * @param list<GateInput> $inputs
     *
     * @return array<string, bool>
     */
    private function admissions(string $view, EdgeEvidenceTally $tally, PopulationIdentity $identity, array $inputs, bool $isCertain): array
    {
        $admitted = [];
        foreach ($this->declarations as [$channel, $declaration]) {
            if (!$this->applies($channel->code, $tally, $view)) {
                continue;
            }
            $facts = $inputs;
            if (\in_array($channel->code, ArchitectureChannels::RETURN_PATH_CHANNELS, true)) {
                array_splice($facts, 1, 0, [GateInput::context('edgeAssignmentsCertain', $isCertain)]);
            }
            $admitted[$channel->code] = $this->context->admit($channel->code, $channel, SymbolLevel::Class_, $identity, $declaration, $facts);
        }

        return $admitted;
    }

    private function applies(string $channel, EdgeEvidenceTally $tally, string $view): bool
    {
        return match ($channel) {
            ArchitectureChannels::GROUP_CYCLE => $tally->checkAllowedCycles,
            ArchitectureChannels::CONTRACT_LEAK => $this->views->get($view)->hasEncapsulation,
            default => true,
        };
    }
}
