<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Contract;

use Qualimetrix\Analysis\Finding\Contract\Filter\FindingFilterStageResult;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;

/**
 * Everything {@see BaselineCeilingStage::judgeAll()} learns from one pass
 * over one list of findings: the filtered/promoted result, the entries
 * whose identity was absent from that same list, and the entries the loader could
 * not apply at all.
 *
 * **Why this exists instead of a second method call.** Staleness is "absent
 * from the set the ceiling measured", and the set the ceiling measured is
 * whatever it was just handed — so answering it from anything but the exact
 * list {@see BaselineCeilingStage::apply()} would judge is how a caller ends
 * up asking two questions of two different sets that only agree by
 * accident. Bundling the answer into the one call that does the judging
 * makes the two disagreeing impossible rather than merely undocumented.
 *
 * **Why the stage contract does not carry it.** `staleEntries` and
 * `inertEntries` are `list<BaselineEntry>` and `list<InertBaselineEntry>`,
 * and Finding, which owns
 * {@see \Qualimetrix\Analysis\Finding\Contract\Filter\FindingFilterStageInterface},
 * may not depend on Baseline. A caller that needs them calls
 * {@see BaselineCeilingStage::judgeAll()} on the concrete type.
 *
 * @qmx-threshold health.cohesion 40.0 -- Independent immutable observations or stateless declaration operations intentionally have no shared instance-field graph; this finite class boundary keeps a further cohesion loss visible.
 */
final readonly class CeilingOutcome
{
    /**
     * @param list<BaselineEntry> $staleEntries entries whose identity did not appear in the
     *                                          measured list; reported, never acted on
     * @param list<InertBaselineEntry> $inertEntries every entry the loader read but could not
     *                                               apply, unconditional on what was measured —
     *                                               `check` names them so a user can act
     * @param list<BaselineEntry> $unmeasuredEntries
     * @param list<BaselineEntry> $outsideCoverageEntries
     * @param list<BaselineEntry> $notComparedEntries
     * @param array<string, string> $statuses Identity key to verdict.
     * @param array<string, string> $reasons Identity key to exact reason code.
     *
      * @qmx-threshold code-smell.long-parameter-list 9 -- Accepted, stale, unmeasured and refused comparisons belong to one filtering result and its exact baseline identities.
     */
    public function __construct(
        public FindingFilterStageResult $result,
        public array $staleEntries,
        public array $inertEntries,
        public array $unmeasuredEntries = [],
        public array $outsideCoverageEntries = [],
        public array $notComparedEntries = [],
        public array $statuses = [],
        public array $reasons = [],
    ) {}

    /**
     * Count entries before Git or drill-down selection. Inert lines can share an identity.
     *
     * @return array{withinAccepted: int, worsened: int, stale: int, unmeasured: int, outsideCoverage: int, notCompared: int, inert: int, reasons: array<string, int>}
     */
    public function entryCounts(): array
    {
        $counts = array_count_values($this->statuses);
        $reasons = array_count_values($this->reasons);
        foreach ($this->inertEntries as $entry) {
            $code = $entry->reason->value;
            $reasons[$code] = ($reasons[$code] ?? 0) + 1;
        }
        ksort($reasons);

        return [
            'withinAccepted' => $counts['accepted'] ?? 0,
            'worsened' => $counts['worsened'] ?? 0,
            'stale' => $counts['stale'] ?? 0,
            'unmeasured' => $counts['unmeasured'] ?? 0,
            'outsideCoverage' => $counts['outside-coverage'] ?? 0,
            'notCompared' => $counts['not-compared'] ?? 0,
            'inert' => \count($this->inertEntries),
            'reasons' => $reasons,
        ];
    }

    public function statusFor(\Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity $identity): ?string
    {
        return $this->statuses[$identity->key()] ?? null;
    }

    public function reasonFor(\Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity $identity): ?string
    {
        return $this->reasons[$identity->key()] ?? null;
    }
}
