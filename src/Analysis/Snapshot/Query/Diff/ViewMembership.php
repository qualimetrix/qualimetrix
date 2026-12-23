<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use UnexpectedValueException;

/**
 * @phpstan-import-type Changes from RowDiff
 *
 * @phpstan-type Member array{view:string, name:string, layer:?string, edgeEndOnly:bool, uncertain:bool}
 * @phpstan-type Membership array{view:string, name:string, layer:?string, edgeEndOnly:bool, uncertain:bool, contender:?string}
 * @phpstan-type Surface array{membership:list<Membership>, exposes:list<Member>}
 */
final class ViewMembership
{
    /** @return array{membership:Changes, exposes:Changes} */
    public static function compare(AssignmentEvidence $before, AssignmentEvidence $after, int $limit): array
    {
        $old = self::collect($before);
        $new = self::collect($after);

        return [
            'membership' => RowDiff::rows($old['membership'], $new['membership'], $limit),
            'exposes' => RowDiff::rows($old['exposes'], $new['exposes'], $limit),
        ];
    }

    /** @return Surface */
    private static function collect(AssignmentEvidence $views): array
    {
        $layers = [];
        foreach ($views->viewNames() as $view) {
            $layers[$view] = array_flip($views->metadata($view)['layers']);
        }
        $membership = $exposes = [];
        foreach ($views->assignments() as $row) {
            $name = $row['observedName'];
            $view = $row['viewName'];
            $member = self::member($row);
            $layer = $member['layer'];
            $membership[] = $member + ['contender' => null];
            $contenders = $row['contenders'] ?? throw new UnexpectedValueException('Missing membership contenders.');
            foreach ($contenders as $contender) {
                $membership[] = $member + ['contender' => $contender];
            }
            // Exposure is meaningful for the owning layer of a declared class only.
            if ($layer !== null && !$row['edgeEndOnly'] && $views->explain($name, $view, $layers[$view][$layer])['exposed'] === true) {
                $exposes[] = $member;
            }
        }

        return compact('membership', 'exposes');
    }

    /**
     * @param array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>} $row
     *
     * @return Member
     */
    private static function member(array $row): array
    {
        return [
            'view' => $row['viewName'],
            'name' => $row['observedName'],
            'layer' => $row['matches'][0]['layerName'] ?? null,
            'edgeEndOnly' => $row['edgeEndOnly'],
            'uncertain' => ($row['undecided'] ?? throw new UnexpectedValueException('Missing membership uncertainty.')) !== [],
        ];
    }
}
