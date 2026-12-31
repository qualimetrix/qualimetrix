<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceControl;
use Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceDecision;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ObservedLimits;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * Default implementation of RuleExecutionInterface.
 *
 * Executes the producers admitted by the resolved invocation snapshot and
 * publishes their findings through the same channel decisions.
 */
final class RuleExecution implements RuleExecutionInterface
{
    public function __construct(
        private readonly RuleMaterialization $materialization,
        private readonly ProfilerInterface $profiler,
        private readonly FindingPublication $publication,
    ) {}

    public function execute(AnalysisContext $context, ?string $restrictToProducer = null, ?LimitWatch $watch = null): RuleExecutionResult
    {
        $this->publication->prepareSnapshot();
        $produced = [];
        $published = [];
        $profiler = $this->profiler;

        $this->publication->begin();

        $enablement = $this->publication->readyEnablement();
        $population = $this->publication->populationSession($enablement, $restrictToProducer);
        $population->watchLimits($watch);
        $identity = new RuleExecutionIdentity();
        $context = $context->withPopulationTrace($population, $identity);
        $removed = [];
        foreach ($this->materialization->activeRules($enablement, $restrictToProducer) as $rule) {
            $ruleName = $rule->getName();

            // One span, and the validators run inside it: a configuration
            // validator occupies its producer's slot in the execution order,
            // which is what keeps the position of its findings — and therefore
            // the order of every report that does not sort — exactly where it
            // was while the diagnostics lived in the rule class.
            $spanName = 'rule.' . $ruleName;
            $profiler->start($spanName, 'rules');
            $ruleFindings = $rule->analyze($context);
            $this->publication->prepareSnapshot();
            foreach ($this->materialization->validatorsFor($ruleName) as $validator) {
                $ruleFindings = [...$ruleFindings, ...$this->validate($validator, $context)];
            }
            $profiler->stop($spanName);

            $produced = [...$produced, ...$ruleFindings];
            $published = [...$published, ...$this->publication->published($ruleName, $ruleFindings, $enablement, $restrictToProducer, $removed)];
        }

        $levelActivity = $this->publication->levelActivity();

        $result = $this->publication->complete($produced, $published, $levelActivity, $removed, $enablement, $this->decisions($context, $watch));
        return new RuleExecutionResult(
            $result->produced,
            $result->published,
            $result->exclusions,
            $result->levelActivity,
            $result->selection,
            $population->freeze(),
            $identity,
        );
    }

    /** @return array<string, NamespaceDecision> */
    private function decisions(AnalysisContext $context, ?LimitWatch $watch): array
    {
        $subject = $watch?->subject;
        if ($subject === null || ($namespace = self::namespaceName($subject)) === null) {
            return [];
        }
        $path = self::measuredNamespace($context, $subject);
        $metrics = $path === null ? null : $context->metrics->get($path);

        $rows = [];
        foreach ($this->publication->ruleConfiguration->channelUniverse()->staticDeclarations() as $code => $declaration) {
            $metric = $declaration->judges?->namespaceControl;
            if ($metric !== null) {
                $rows[$code] = $this->decision($watch, $subject, $namespace, $code, [$metric, $metrics?->get($metric)]);
            }
        }
        ksort($rows);

        return $rows;
    }

    /** Repository lookups can fold spelling; a baseline identity must match exactly. */
    private static function measuredNamespace(AnalysisContext $context, string $subject): ?SymbolPath
    {
        foreach ($context->metrics->all(SymbolLevel::Namespace_) as $info) {
            if ($info->symbolPath->toCanonical() === $subject) {
                return $info->symbolPath;
            }
        }

        return null;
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
        $configuration = $this->publication->ruleConfiguration;
        $producer = $configuration->channelUniverse()->producerOf($code) ?? throw new LogicException('Missing namespace control producer.');
        $options = $configuration->resolvedOptions()->for($producer);
        $level = SymbolLevel::Namespace_;
        $target = $options instanceof HierarchicalRuleOptionsInterface ? $options->forLevel($level) : $options;
        if (!$target instanceof NamespaceControl) {
            throw new LogicException('Missing namespace control options.');
        }
        $channel = new FindingChannel($code);
        $selection = $this->publication->readyEnablement()->selectionFor($channel, $level);
        $selected = $selection['state'] === 'selected';

        return new NamespaceDecision(
            $subject,
            $channel,
            $selection,
            $measurement,
            $watch->bandFor($producer) ?? $target->decisionBand($namespace),
            $selected ? $watch->failureFor($code) : null,
            $selected ? $watch->evaluationFor($code) : null,
        );
    }

    /**
     * Runs one validator and refuses a finding on a channel it did not
     * declare.
     *
     * This is where the discriminator is enforced rather than merely
     * described. "Configuration error" is now a consequence of the producing
     * type, so a validator emitting on a rule-declared channel would publish a
     * finding classified as ordinary debt from a producer that has no
     * thresholds, no baseline story and no suppression — the exact confusion
     * the split exists to remove. It is a wiring error, so it ends the run.
     *
     * @return list<Finding>
     */
    private function validate(ConfigurationValidatorInterface $validator, AnalysisContext $context): array
    {
        $declared = $validator::channelDeclarations();
        $findings = $validator->validate($context);

        foreach ($findings as $finding) {
            $key = $finding->channel()->code;

            if (isset($declared[$key])) {
                continue;
            }

            throw new LogicException(\sprintf(
                'Configuration validator %s emitted a finding on channel "%s", which it does not declare.'
                . ' A validator\'s findings are configuration errors by virtue of its type; emitting on a'
                . ' channel declared elsewhere would publish one under the wrong classification.',
                $validator::class,
                $key,
            ));
        }

        return $findings;
    }

    public function allRules(): array
    {
        return $this->materialization->allProducers($this->publication->enablement());
    }
}
