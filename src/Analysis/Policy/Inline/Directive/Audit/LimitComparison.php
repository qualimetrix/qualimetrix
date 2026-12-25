<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Directive\Audit;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\InertLimit;

/**
 * What one directive does to the limits its subjects are judged against, read
 * off the run with it and the run without it.
 */
final readonly class LimitComparison
{
    /** Stands beside the axes for a subject only one of the runs judged. */
    private const string POPULATION = 'population';

    /** @param list<string> $guardAxes boundaries that would make a guard if the directive wrote only them */
    private function __construct(
        public bool $tightens,
        public bool $loosens,
        public array $guardAxes,
    ) {}

    /** Null when the rule judged none of the directive's subjects in either run. */
    public static function of(AuthoredDirectiveGroup $group, LimitWatch $with, LimitWatch $without): ?self
    {
        $judged = false;
        $stricter = [];
        $looser = [];

        foreach ($group->subjects as $subject) {
            $changes = self::changes($with->limitOf($group->rule, $subject), $without->limitOf($group->rule, $subject));
            $judged = $judged || $changes !== null;
            $stricter += array_filter($changes ?? [], static fn(int $change): bool => $change < 0);
            $looser += array_filter($changes ?? [], static fn(int $change): bool => $change > 0);
        }
        if (!$judged) {
            return null;
        }

        $guardAxes = isset($looser[self::POPULATION]) || $with->movesJointly($group->rule)
            ? []
            : array_diff_key($stricter, $looser, [self::POPULATION => true]);

        return new self($stricter !== [], $looser !== [], array_keys($guardAxes));
    }

    /** No boundary got looser and at least one got stricter. */
    public function onlyTightens(): bool
    {
        return $this->tightens && !$this->loosens;
    }

    /**
     * What to tell the author of a directive that moved nothing and is not a
     * guard.
     *
     * @param list<AuthoredDirectiveGroup> $measurable
     */
    public function explain(AuthoredDirectiveGroup $group, array $measurable): InertLimit
    {
        if (!$this->loosens) {
            $repeated = array_find(
                $measurable,
                static fn(AuthoredDirectiveGroup $other): bool => $other !== $group && $group->repeats($other),
            );

            return InertLimit::unchanged($repeated?->site());
        }

        return $this->tightens ? InertLimit::mixed($group->formOf($this->guardAxes)) : InertLimit::looser();
    }

    /**
     * Per axis, negative for stricter and positive for looser.
     *
     * A directive can move the population gate of its rule, so a subject
     * judged by one run only is a difference in strictness and not a gap.
     *
     * @param array<string, ThresholdBoundary>|null $with
     * @param array<string, ThresholdBoundary>|null $without
     *
     * @return array<string, int>|null
     */
    private static function changes(?array $with, ?array $without): ?array
    {
        if ($with === null || $without === null) {
            return $with === $without ? null : [self::POPULATION => $without === null ? -1 : 1];
        }

        $changes = array_map(static fn(): int => 1, array_diff_key($without, $with));
        foreach ($with as $axis => $boundary) {
            $changes[$axis] = isset($without[$axis]) ? $boundary->compareStrictness($without[$axis]) : -1;
        }

        return $changes;
    }
}
