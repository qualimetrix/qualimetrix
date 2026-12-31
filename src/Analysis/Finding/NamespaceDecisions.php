<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Control\NamespaceControl;
use Qualimetrix\Analysis\Finding\Contract\Control\NamespaceDecision;
use Qualimetrix\Analysis\Finding\Contract\Control\ObservedLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;

use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;

final readonly class NamespaceDecisions
{
    /** @param Closure(FindingChannel, SymbolLevel): array{state: 'selected'|'disabled'|'filtered', cause: ?string} $selection */
    public function __construct(private RuleConfigurationInterface $configuration, private Closure $selection) {}

    /** @return array<string, NamespaceDecision> */
    public function collect(ObservedLimits $watch): array
    {
        $subject = $watch->subject;
        if (($namespace = self::namespaceName($subject)) === null) {
            return [];
        }
        $rows = [];
        foreach ($this->configuration->channelUniverse()->staticDeclarations() as $code => $declaration) {
            $metric = $declaration->judges?->namespaceControl;
            if ($metric !== null) {
                $rows[$code] = $this->decision($watch, $subject, $namespace, $code, [$metric, ($watch->measurement)($metric)]);
            }
        }
        ksort($rows);

        return $rows;
    }

    private static function namespaceName(string $subject): ?string
    {
        $prefix = SymbolType::Namespace_->canonicalPrefix();
        if (!str_starts_with($subject, $prefix)) {
            return null;
        }
        $namespace = rawurldecode(substr($subject, \strlen($prefix)));
        if (SymbolPath::forNamespace($namespace)->toCanonical() !== $subject) {
            return null;
        }

        return $namespace;
    }

    /** @param array{string, int|float|null} $measurement */
    private function decision(ObservedLimits $watch, string $subject, string $namespace, string $code, array $measurement): NamespaceDecision
    {
        $configuration = $this->configuration;
        $producer = $configuration->channelUniverse()->producerOf($code) ?? throw new LogicException('Missing namespace control producer.');
        $options = $configuration->resolvedOptions()->for($producer);
        $level = SymbolLevel::Namespace_;
        $target = $options instanceof HierarchicalRuleOptionsInterface ? $options->forLevel($level) : $options;
        if (!$target instanceof NamespaceControl) {
            throw new LogicException('Missing namespace control options.');
        }
        $channel = new FindingChannel($code);
        $selection = ($this->selection)($channel, $level);
        $band = $watch->bandFor($producer) ?? $target->decisionBand($namespace);
        if ($selection['state'] === 'selected' && $band->outside) {
            $selection = ['state' => 'outside', 'cause' => 'no-matching-limit'];
        }
        $selected = $selection['state'] === 'selected';

        return new NamespaceDecision(
            $subject,
            $channel,
            $selection,
            $measurement,
            $band,
            $selected ? $watch->failureFor($code) : null,
            $selected ? $watch->evaluationFor($code) : null,
        );
    }

}
