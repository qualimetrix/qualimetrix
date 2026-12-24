<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Rule;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Submits lazy population inputs under the rule's channel. */
trait RulePopulationAdmission
{
    private readonly FindingChannel $populationChannel;

    /**
     * @param Closure(MetricBag): iterable<GateInput> $inputs
     * @param iterable<GateInput> $before
     */
    protected function admittedMetrics(AnalysisContext $context, MetricSubject $subject, ChannelDeclaration $declaration, Closure $inputs, iterable $before = [], string $unit = 'declaration', ?SymbolLevel $level = null): ?MetricBag
    {
        $metrics = null;
        $admitted = $this->admitSubject(
            $context,
            $subject,
            $declaration,
            (static function () use ($context, $subject, $inputs, $before, &$metrics): iterable {
                yield from $before;
                $metrics = $context->metrics->getSubject($subject);
                yield from $inputs($metrics);
            })(),
            $level ?? MetricSubject::levelOfCanonical($subject->toCanonical()),
            $unit,
        );
        return $admitted ? $metrics : null;
    }

    /** @param iterable<GateInput> $inputs */
    protected function admitSubject(AnalysisContext $context, MetricSubject $subject, ChannelDeclaration $declaration, iterable $inputs, SymbolLevel $level, string $unit = 'declaration'): bool
    {
        return $context->admit(
            $this->getName(),
            $this->populationChannel,
            $level,
            PopulationIdentity::subject($subject, $unit),
            $declaration,
            $inputs,
        );
    }

    /** @param iterable<GateInput> $inputs */
    protected function admitOccurrence(AnalysisContext $context, MetricSubject $subject, int $ordinal, ChannelDeclaration $declaration, iterable $inputs): bool
    {
        return $context->admit(
            $this->getName(),
            $this->populationChannel,
            MetricSubject::levelOfCanonical($subject->toCanonical()),
            PopulationIdentity::occurrence($subject->toCanonical(), $ordinal),
            $declaration,
            $inputs,
        );
    }

    /**
     * @param iterable<SymbolInfo> $roster
     *
     * @return iterable<array{SymbolInfo, MetricSubject, MetricBag}>
     */
    protected function admittedDeclarations(AnalysisContext $context, ChannelDeclaration $declaration, iterable $roster, SymbolLevel $level, string $valueSource, ?string $kindSource = null, string $unit = 'declaration'): iterable
    {
        foreach ($roster as $info) {
            $subject = $info->subject ?? throw new LogicException('Metric judgement requires an exact declaration subject');
            $before = $kindSource === null ? [] : [GateInput::kind($kindSource, $subject->toSymbolPath()->getType())];
            $metrics = $this->admittedMetrics($context, $subject, $declaration, static fn(MetricBag $metrics): array => [GateInput::metrics($valueSource, $metrics)], $before, $unit, $level);
            if ($metrics !== null) {
                yield [$info, $subject, $metrics];
            }
        }
    }
}
