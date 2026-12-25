<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Threshold;

use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Core\Symbol\MetricSubject;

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

    /** @var array<string, true> */
    private array $joint = [];

    /** @param array<string, list<MetricSubject>> $subjectsByProducer */
    public function __construct(array $subjectsByProducer)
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
    public function recordLimit(string $producer, MetricSubject $subject, array $boundaries): void
    {
        $key = $subject->toCanonical();
        if (isset($this->watched[$producer][$key])) {
            $this->limits[$producer][$key] = $boundaries;
        }
    }

    /**
     * A limit whose boundaries an override can only move together.
     *
     * @param list<ThresholdBoundary> $boundaries
     */
    public function recordJointLimit(string $producer, MetricSubject $subject, array $boundaries): void
    {
        $this->joint[$producer] = true;
        $this->recordLimit($producer, $subject, $boundaries);
    }

    public function recordNotAdmitted(string $producer, PopulationIdentity $identity): void
    {
        if (isset($this->watched[$producer][$identity->canonical])) {
            $this->notAdmitted[$producer][$identity->canonical] = true;
        }
    }

    public function movesJointly(string $producer): bool
    {
        return isset($this->joint[$producer]);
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
