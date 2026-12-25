<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Directive\Audit;

use Qualimetrix\Analysis\Finding\Contract\Finding;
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

    /**
     * @param array<string, list<ThresholdBoundary>> $tightened the stricter boundaries of each subject
     * @param list<string> $looserAxes
     */
    private function __construct(
        private AuthoredDirectiveGroup $group,
        public bool $tightens,
        public bool $loosens,
        private array $tightened,
        private array $looserAxes,
    ) {}

    /** Null when the rule judged none of the directive's subjects in either run. */
    public static function of(AuthoredDirectiveGroup $group, LimitWatch $with, LimitWatch $without): ?self
    {
        $judged = false;
        $stricter = [];
        $looser = [];
        $tightened = [];

        foreach ($group->subjects as $subject) {
            $own = $with->limitOf($group->rule, $subject);
            $changes = self::changes($own, $without->limitOf($group->rule, $subject));
            $judged = $judged || $changes !== null;
            $tighter = array_filter($changes ?? [], static fn(int $change): bool => $change < 0);
            $stricter += $tighter;
            $looser += array_filter($changes ?? [], static fn(int $change): bool => $change > 0);
            $tightened[$subject->toCanonical()] = array_values(array_intersect_key($own ?? [], $tighter));
        }

        return $judged
            ? new self($group, $stricter !== [], $looser !== [], $tightened, array_keys(array_diff_key($looser, [self::POPULATION => true])))
            : null;
    }

    /** No boundary got looser and at least one got stricter. */
    public function onlyTightens(): bool
    {
        return $this->tightens && !$this->loosens;
    }

    /**
     * Whether a value already passes a boundary the directive made stricter.
     *
     * A finding names only the boundary of its own severity, so one reported
     * as an error looks the same however far below it the warning moves. The
     * value has passed the boundary the finding names, hence every boundary no
     * looser than it; that holds where the published value is rounded. The
     * value itself decides the rest, a warning looser than the error.
     *
     * @param list<Finding> $produced the run with the directive in force
     */
    public function isPassedIn(array $produced): bool
    {
        foreach ($produced as $finding) {
            if ($finding->ruleName !== $this->group->rule || $finding->threshold === null) {
                continue;
            }
            $value = $finding->metricValue ?? $finding->threshold;
            foreach ($this->tightened[$finding->subject->toCanonical()] ?? [] as $boundary) {
                if ($boundary->isNoLooserThan($finding->threshold) || $boundary->isPassedBy($value)) {
                    return true;
                }
            }
        }

        return false;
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
