<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\DeclaresPopulationGates;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Match before minimum-size gates and before choosing the most specific limit. */
final readonly class LimitAudit
{
    use DeclaresPopulationGates;

    private FindingChannel $channel;

    public function __construct(private string $producer, string $code)
    {
        $this->channel = new FindingChannel($code);
    }

    public function declaration(): ChannelDeclaration
    {
        $unit = 'configured-namespace-limit';
        $level = SymbolLevel::Project;
        return ChannelDeclaration::magnitude(WorseDirection::Higher, $level)
            ->withoutConfiguredWarningBoundary()
            ->describedAs('Reports namespace limits of ' . $this->producer . ' matching no namespace with its own type declarations')
            ->withGates(
                self::populationGate('scope', $this->channel, $level, $unit, new ContextGuard('namespaceLimitReachable'), 'The run cannot locate this namespace limit in fully analysed roots.'),
                self::populationGate('removed-code', $this->channel, $level, $unit, new ContextGuard('namespaceLimitObserved'), 'Removed code may declare a matching namespace.'),
            );
    }

    /** @return list<Finding> */
    public function findings(AnalysisContext $context, NamespaceLimits $limits): array
    {
        if ($limits->entries === [] || !$context->requiresEvidence($this->producer, $this->channel, SymbolLevel::Project)) {
            return [];
        }
        $names = self::declaringNames($context);
        $declaration = $this->declaration();
        $findings = [];
        foreach ($limits->entries as $limit) {
            $miss = new LimitMiss($this->producer, $limit, $names);
            $admitted = $this->admit($context, $miss, $declaration);
            $breaches = $admitted && !$miss->bound ? [$miss->finding($this->channel->code)] : [];
            $key = 'selector:' . $limit->pattern->definition->display();
            if ($context->expectsPolicy($this->producer, $key)) {
                $context->recordPolicy($this->producer, $key, $admitted ? [] : ['The project scope cannot prove the selector absent.'], $breaches);
            }
            array_push($findings, ...$breaches);
        }
        return $findings;
    }

    private function admit(AnalysisContext $context, LimitMiss $miss, ChannelDeclaration $declaration): bool
    {
        return $context->admit($this->producer, $this->channel, SymbolLevel::Project, $miss->identity(), $declaration, [
            GateInput::context('namespaceLimitReachable', $miss->bound || $miss->reachable($context)),
            GateInput::context('namespaceLimitObserved', $miss->bound || $miss->judged($context)),
        ]);
    }

    /** @return list<string> */
    private static function declaringNames(AnalysisContext $context): array
    {
        $own = [];
        foreach ($context->metrics->allClassDeclarations() as $info) {
            $own[strtolower($info->symbolPath->namespace ?? '')] = true;
        }
        $names = [];
        foreach ($context->metrics->all(SymbolLevel::Namespace_) as $info) {
            $name = $info->symbolPath->namespace ?? '';
            if (isset($own[strtolower($name)])) {
                $names[] = $name;
            }
        }
        return $names;
    }
}
