<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\OptionActivity;
use Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;

use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;

final readonly class ResolvedRuleOptions
{
    /** @var list<PolicyObligation> */
    private array $obligations;

    /**
     * @param list<string> $sources
     * @param array<string, RuleOptionsInterface> $options
     * @param array<string, RuleSuppression> $suppressions
     * @param array<string, array<string, OptionActivity>> $activity producer => level or empty key => switch
     */
    public function __construct(private array $options, private array $suppressions, private array $activity = [], private array $sources = [])
    {
        $seen = [];
        $obligations = [];
        foreach ($options as $producer => $option) {
            if (!$option instanceof PolicyOptionsInterface) {
                continue;
            }
            foreach ($option->policyObligations() as $item) {
                if ($item->owner !== $producer || isset($seen[$producer][$item->key])) {
                    throw new LogicException('Wrong owner or duplicate policy obligation: ' . $item->describe());
                }
                $seen[$producer][$item->key] = true;
                $obligations[] = $item;
            }
        }
        $this->obligations = $obligations;
    }

    /** @param Closure(string, Channel\FindingChannel, \Qualimetrix\Core\Symbol\SymbolLevel): ?string $omission */
    public function policySeed(Closure $omission): ?PolicyCoverage
    {
        $answers = [];
        foreach ($this->obligations as $item) {
            $cause = $omission($item->owner, $item->channel, $item->level);
            // A long import chain is reported once per producer, not once per selected pair.
            if ($item->directionDeclaration !== null && $cause !== null && \strlen($cause) > 256) {
                $cause = "Selection disabled this check. See --format=suppressed, notRun, producer={$item->owner} (statement and layer).";
            }
            $cause ??= $item->overrideReason;
            $answers[] = [
                'obligation' => $item,
                'state' => $cause === null ? 'unjudged' : 'skipped',
                'reasons' => [$cause ?? 'No answer was recorded during rule execution.'],
                'breaches' => [],
            ];
        }
        return $answers === [] ? null : new PolicyCoverage($this->sources, $answers);
    }

    public function for(string $producer): RuleOptionsInterface
    {
        return $this->options[$producer] ?? throw new LogicException(\sprintf('No resolved options for producer "%s".', $producer));
    }

    public function hasObligation(string $channel): bool
    {
        return array_any($this->obligations, static fn(PolicyObligation $item): bool => $item->channel->code === $channel);
    }

    /** @return array<string, RuleOptionsInterface> */
    public function all(): array
    {
        return $this->options;
    }

    /** @return list<string> */
    public function namespaceLimitHeads(string $producer): array
    {
        $options = $this->options[$producer] ?? null;
        return $options instanceof NamespaceLimitOptionsInterface ? $options->namespaceLimitHeads() : [];
    }

    public function selectsNamespace(string $producer, string $namespace): bool
    {
        $options = $this->options[$producer] ?? null;
        return !$options instanceof NamespaceLimitOptionsInterface || $options->selectsNamespace($namespace);
    }

    public function suppressionFor(string $producer): RuleSuppression
    {
        $this->for($producer);
        return $this->suppressions[$producer] ?? throw new LogicException(\sprintf('No resolved suppression for producer "%s".', $producer));
    }

    public function activityOf(string $producer, ?\Qualimetrix\Core\Symbol\SymbolLevel $level): OptionActivity
    {
        $this->for($producer);
        $slot = $level === null ? '' : $level->value;
        return $this->activity[$producer][$slot]
            ?? throw new LogicException(\sprintf('No resolved activity for producer "%s" at level "%s".', $producer, $slot));
    }
}
