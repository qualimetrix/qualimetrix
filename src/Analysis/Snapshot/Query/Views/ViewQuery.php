<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Views;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use UnexpectedValueException;

/**
 * Exact names have been resolved by the caller. The verified matrix is ordered
 * by observed name, then view declaration; only its requested prefix is read.
 *
 * @phpstan-import-type Assignment from AssignmentSummary
 * @phpstan-import-type Layer from LayerDetails
 * @phpstan-import-type Names from EvidenceLimit
 */
final class ViewQuery
{
    /** @return array{hasViews:bool,assignments:array{items:list<Assignment>,omitted:int}} */
    public function assignment(AssignmentEvidence $facts, ?string $class, ?string $view, int $limit): array
    {
        $summary = new AssignmentSummary(new EvidenceLimit($limit));
        $views = $facts->viewNames();
        $total = ($class === null ? \count($facts->observedNames()) : 1) * ($view === null ? \count($views) : 1);
        $items = [];
        foreach (self::selected($facts, $class, $view) as $row) {
            $items[] = $summary->project($row, $facts->metadata($row['viewName']));
            if (\count($items) === min($total, $limit)) {
                break;
            }
        }
        if (\count($items) !== min($total, $limit)) {
            throw new UnexpectedValueException('Missing view assignment evidence.');
        }

        return [
            'hasViews' => $views !== [],
            'assignments' => ['items' => $items, 'omitted' => $total - \count($items)],
        ];
    }

    /** @return array{assignment:Assignment,emptyTemplates:Names,layers:array{items:list<Layer>,omitted:int}} */
    public function explain(AssignmentEvidence $facts, string $class, string $view, int $limit): array
    {
        $preview = new EvidenceLimit($limit);
        $assignment = $this->assignment($facts, $class, $view, $limit);

        return [
            'assignment' => $assignment['assignments']['items'][0],
            'emptyTemplates' => $preview->names($facts->metadata($view)['emptyTemplates']),
            'layers' => (new LayerDetails($preview))->layers($facts, $class, $view),
        ];
    }

    /**
     * Grouping precedes preview limits. A definite non-member has an empty list.
     *
     * @return array<string,list<string>>
     */
    public function groups(AssignmentEvidence $facts, string $view): array
    {
        $groups = [];
        foreach ($this->groupings($facts, $view) as $class => $membership) {
            $groups[$class] = $membership['groups'];
        }

        return $groups;
    }

    /**
     * Even one possible owner may be uncertain. Keep that fact independent of
     * both the group count and uncertainty in the view's template expansion.
     *
     * @return iterable<string,array{groups:list<string>,uncertain:bool,provisional:bool}>
     */
    public function groupings(AssignmentEvidence $facts, string $view): iterable
    {
        $provisional = $facts->metadata($view)['provisional'];
        foreach (self::selected($facts, null, $view) as $row) {
            $assigned = $row['matches'][0]['layerName'] ?? null;
            $uncertain = $row['undecided'] !== [];
            yield $row['observedName'] => [
                'groups' => $uncertain ? $row['contenders'] : ($assigned === null ? [] : [$assigned]),
                'uncertain' => $uncertain,
                'provisional' => $provisional,
            ];
        }
    }

    /** @return iterable<array<string,mixed>> */
    private static function selected(AssignmentEvidence $facts, ?string $class, ?string $view): iterable
    {
        foreach ($facts->assignments() as $row) {
            if (($class === null || $row['observedName'] === $class) && ($view === null || $row['viewName'] === $view)) {
                yield $row;
            }
        }
    }
}
