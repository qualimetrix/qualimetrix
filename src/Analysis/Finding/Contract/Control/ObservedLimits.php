<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Control;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** An absent cell was never visited; a null failure is a positive admission. */
final class ObservedLimits
{
    /** @var array<string, array{gate: string, reason: string, dataGap: bool}|null> */
    private array $admissions = [];

    /** @var array<string, DecisionBand> */
    private array $bands = [];

    /** @var array<string, ComparisonOutcome> */
    private array $comparisons = [];

    /** @param Closure(string): (int|float|null) $measurement */
    public function __construct(public readonly string $subject, public readonly Closure $measurement) {}

    public function recordBand(string $producer, MetricSubject $subject, object $options): void
    {
        if ($options instanceof NamespaceControl && $subject->toCanonical() === $this->subject) {
            $this->bands[$producer] = $options->decisionBand();
        }
    }

    /** @param array{gate: string, reason: string, dataGap: bool}|null $failure */
    public function admission(FindingChannel $channel, SymbolLevel $level, PopulationIdentity $identity, ?array $failure): void
    {
        if ($level === SymbolLevel::Namespace_ && $identity->canonical === $this->subject) {
            $this->admissions[$channel->code] ??= $failure;
        }
    }

    public function compared(string $channel, MetricSubject $subject, ComparisonOutcome $severity): void
    {
        if ($this->subject === $subject->toCanonical()) {
            $this->comparisons[$channel] = $severity;
        }
    }

    public function bandFor(string $producer): ?DecisionBand
    {
        return $this->bands[$producer] ?? null;
    }

    /** @return array{gate: string, reason: string, dataGap: bool}|null */
    public function failureFor(string $channel): ?array
    {
        return $this->admissions[$channel] ?? null;
    }

    /** @return 'below'|'warning'|'error'|null */
    public function evaluationFor(string $channel): ?string
    {
        if (!\array_key_exists($channel, $this->admissions) || $this->admissions[$channel] !== null) {
            return null;
        }
        if (!\array_key_exists($channel, $this->comparisons)) {
            throw new LogicException('Missing comparison for admitted control ' . $channel . ' on ' . $this->subject);
        }
        return $this->comparisons[$channel]->value;
    }
}
