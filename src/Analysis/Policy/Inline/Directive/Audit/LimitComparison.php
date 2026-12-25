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

    /** @param list<string> $looserAxes */
    private function __construct(
        private AuthoredDirectiveGroup $group,
        public bool $tightens,
        public bool $loosens,
        private array $looserAxes,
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

        return $judged
            ? new self($group, $stricter !== [], $looser !== [], array_keys(array_diff_key($looser, [self::POPULATION => true])))
            : null;
    }

    /** No boundary got looser and at least one got stricter. */
    public function onlyTightens(): bool
    {
        return $this->tightens && !$this->loosens;
    }

    /**
     * What to tell the author of a directive that moved nothing and does not
     * only tighten.
     *
     * @param list<AuthoredDirectiveGroup> $measurable
     */
    public function explain(array $measurable): InertLimit
    {
        if (!$this->loosens) {
            $repeated = array_find(
                $measurable,
                fn(AuthoredDirectiveGroup $other): bool => $other !== $this->group && $this->group->repeats($other),
            );

            return InertLimit::unchanged($repeated?->site());
        }

        return $this->tightens ? InertLimit::mixed($this->looserAxes) : InertLimit::looser();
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
