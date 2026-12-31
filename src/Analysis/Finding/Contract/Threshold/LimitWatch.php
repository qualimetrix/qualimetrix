<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Threshold;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * The boundaries one rule execution judged a chosen set of subjects against.
 *
 * A caller creates one per execution and reads it afterwards; an execution
 * without a watch reports nothing. Producer and subject together form the key,
 * because one class can be retuned for several rules and one rule object can
 * run several producers.
 */
final class LimitWatch
{
    /** @var array<string, array<string, true>> */
    private readonly array $watched;

    /** @var array<string, array<string, list<ThresholdBoundary>>> */
    private array $limits = [];

    /** @var array<string, array<string, true>> */
    private array $notAdmitted = [];

    /** @var array<string, array{gate: string, reason: string, dataGap: bool}> */
    private array $failures = [];

    /** @var array<string, DecisionBand> */
    private array $bands = [];

    /** @var array<string, 'below'|'warning'|'error'> */
    private array $evaluations = [];

    /** @param array<string, list<MetricSubject>> $subjectsByProducer */
    public function __construct(array $subjectsByProducer, private readonly ?string $subject = null)
    {
        $watched = [];
        foreach ($subjectsByProducer as $producer => $subjects) {
            foreach ($subjects as $subject) {
                $watched[$producer][$subject->toCanonical()] = true;
            }
        }
        $this->watched = $watched;
    }

    /** @param list<ThresholdBoundary> $boundaries */
    public function recordLimit(string $producer, MetricSubject $subject, array $boundaries, ?object $options = null): void
    {
        $key = $subject->toCanonical();
        if (isset($this->watched[$producer][$key])) {
            $this->limits[$producer][$key] = $boundaries;
        }
        if ($key === $this->subject && $options instanceof NamespaceControl) {
            $this->bands[$producer] = $options->decisionBand();
        }
    }

    /** @param array{gate: string, reason: string, dataGap: bool}|null $failure */
    public function admission(FindingChannel $channel, SymbolLevel $level, PopulationIdentity $identity, ?array $failure): void
    {
        if ($identity->canonical === $this->subject && $level === SymbolLevel::Namespace_ && $failure !== null) {
            $this->failures[$channel->code] ??= $failure;
        }
    }

    public function compared(string $channel, MetricSubject $subject, ?Severity $severity): void
    {
        if ($this->subject === $subject->toCanonical()) {
            $this->evaluations[$channel] = match ($severity) {
                null => 'below',
                Severity::Warning => 'warning',
                Severity::Error => 'error',
                default => throw new LogicException('Unexpected namespace control severity.'),
            };
        }
    }

    /** @return array<string, NamespaceDecision> */
    public function decisions(AnalysisContext $context, RuleConfigurationInterface $configuration, RuleEnablement $enablement): array
    {
        $prefix = SymbolType::Namespace_->canonicalPrefix();
        if ($this->subject === null || !str_starts_with($this->subject, $prefix)) {
            return [];
        }
        $namespace = rawurldecode(substr($this->subject, \strlen($prefix)));
        if (SymbolPath::forNamespace($namespace)->toCanonical() !== $this->subject) {
            return [];
        }
        $level = SymbolLevel::Namespace_;
        $metrics = null;
        foreach ($context->metrics->all($level) as $info) {
            if ($info->symbolPath->toCanonical() === $this->subject) {
                $metrics = $context->metrics->get($info->symbolPath);
                break;
            }
        }
        $rows = [];
        $universe = $configuration->channelUniverse();
        foreach ($universe->staticDeclarations() as $code => $declaration) {
            $metric = $declaration->judges?->namespaceControl;
            if ($metric === null) {
                continue;
            }
            $producer = $universe->producerOf($code) ?? throw new LogicException('Missing namespace control producer.');
            $options = $configuration->resolvedOptions()->for($producer);
            $target = $options instanceof HierarchicalRuleOptionsInterface ? $options->forLevel($level) : $options;
            if (!$target instanceof NamespaceControl) {
                throw new LogicException('Missing namespace control options.');
            }
            $channel = new FindingChannel($code);
            $selection = $enablement->selectionFor($channel, $level);
            $selected = $selection['state'] === 'selected';
            $rows[$code] = new NamespaceDecision(
                $this->subject,
                $channel,
                $selection,
                $metric,
                $metrics?->get($metric),
                $this->bands[$producer] ?? $target->decisionBand($namespace),
                $selected ? ($this->failures[$code] ?? null) : null,
                $selected ? ($this->evaluations[$code] ?? null) : null,
            );
        }
        ksort($rows);
        return $rows;
    }

    public function recordNotAdmitted(string $producer, PopulationIdentity $identity): void
    {
        if (isset($this->watched[$producer][$identity->canonical])) {
            $this->notAdmitted[$producer][$identity->canonical] = true;
        }
    }

    /**
     * The boundaries by axis, or null when the subject was not judged.
     *
     * A rule may read its options before its population gate or after it, so
     * admission is applied here rather than when a limit is recorded.
     *
     * @return array<string, ThresholdBoundary>|null
     */
    public function limitOf(string $producer, MetricSubject $subject): ?array
    {
        $key = $subject->toCanonical();
        if (!isset($this->limits[$producer][$key]) || isset($this->notAdmitted[$producer][$key])) {
            return null;
        }

        $byAxis = [];
        foreach ($this->limits[$producer][$key] as $boundary) {
            $byAxis[$boundary->axis->value] = $boundary;
        }

        return $byAxis;
    }
}
