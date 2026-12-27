<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Match before minimum-size gates and before choosing the most specific limit. */
final readonly class LimitAudit
{
    private FindingChannel $channel;

    public function __construct(private string $producer, string $code)
    {
        $this->channel = new FindingChannel($code);
    }

    /** @return list<Finding> */
    public function findings(AnalysisContext $context, NamespaceLimits $limits, ChannelDeclaration $declaration): array
    {
        if ($limits->entries === [] || !$context->requiresEvidence($this->producer, $this->channel, SymbolLevel::Project)) {
            return [];
        }
        $names = self::declaringNames($context);
        $findings = [];
        foreach ($limits->entries as $limit) {
            $miss = new LimitMiss($this->producer, $limit, $names);
            if ($this->admit($context, $miss, $declaration) && !$miss->bound) {
                $findings[] = $miss->finding($this->channel->code);
            }
        }
        return $findings;
    }

    private function admit(AnalysisContext $context, LimitMiss $miss, ChannelDeclaration $declaration): bool
    {
        $reachable = $miss->reachable($context);
        $observed = $miss->bound || $miss->judged($context);
        $installed = $reachable && $observed && !$miss->bound && $miss->installed($context);
        $identity = $miss->identity($installed ? $miss->sources() : []);
        return $context->admit($this->producer, $this->channel, SymbolLevel::Project, $identity, $declaration, [
            GateInput::context('namespaceLimitReachable', $reachable),
            GateInput::context('namespaceLimitObserved', $observed),
            GateInput::context('configuredValueWrittenHere', !$installed),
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
