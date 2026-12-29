<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use UnexpectedValueException;

/**
 * @phpstan-import-type Changes from RowDiff
 *
 * @phpstan-type Member array{view:string, name:string, layer:?string, edgeEndOnly:bool, uncertain:bool}
 * @phpstan-type Membership array{view:string, name:string, layer:?string, edgeEndOnly:bool, uncertain:bool, contender:?string}
 * @phpstan-type Surface array{Member,list<string>,bool}
 */
final class ViewMembership
{
    /** @return array{membership:Changes, exposes:Changes} */
    public static function compare(AssignmentRead $before, AssignmentRead $after, RowDiff $diff): array
    {
        $membership = new ChangePreview($diff);
        $exposes = new ChangePreview($diff);
        // Names follow encounter order. Index only the first side and consume
        // each unique (view, spelling) pair as the second cursor reaches it.
        $old = [];
        foreach (self::surfaces($before, $diff) as $surface) {
            $member = $surface[0];
            $view = $member['view'];
            $diff->check(80 * (\count($old) + \count($old[$view] ?? []) + 1));
            $old[$view][$member['name']] = $surface;
        }
        foreach (self::surfaces($after, $diff) as $surface) {
            $view = $surface[0]['view'];
            $name = $surface[0]['name'];
            self::changes($old[$view][$name] ?? null, $surface, $diff, $membership, $exposes);
            unset($old[$view][$name]);
        }
        foreach ($old as $remaining) {
            foreach ($remaining as $surface) {
                self::changes($surface, null, $diff, $membership, $exposes);
            }
        }

        return ['membership' => $membership->result(), 'exposes' => $exposes->result()];
    }

    /**
     * @param Surface|null $old
     * @param Surface|null $new
     */
    private static function changes(?array $old, ?array $new, RowDiff $diff, ChangePreview $membership, ChangePreview $exposes): void
    {
        if ($old === $new) {
            return;
        }
        $membership->merge($diff->rows(self::rows($old, $diff), self::rows($new, $diff)));
        $exposes->merge($diff->rows(($old[2] ?? false) ? [$old[0]] : [], ($new[2] ?? false) ? [$new[0]] : []));
    }

    /**
     * @param Surface|null $surface
     *
     * @return list<Membership>
     */
    private static function rows(?array $surface, RowDiff $diff): array
    {
        if ($surface === null) {
            return [];
        }
        $diff->check(1024);
        $rows = [$surface[0] + ['contender' => null]];
        foreach ($surface[1] as $contender) {
            $diff->appending(\count($rows));
            $rows[] = $surface[0] + ['contender' => $contender];
        }

        return $rows;
    }

    /** @return iterable<Surface> */
    private static function surfaces(AssignmentRead $views, RowDiff $diff): iterable
    {
        $layers = [];
        foreach ($views->viewNames() as $view) {
            $names = $views->metadata($view)['layers'];
            $diff->check(80 * (\count($names) + \count($layers)));
            $layers[$view] = array_flip($names);
        }
        foreach ($views->assignments() as $row) {
            $diff->check(1024);
            $name = $row['observedName'];
            $view = $row['viewName'];
            $member = self::member($row);
            $layer = $member['layer'];
            $contenders = $row['contenders'] ?? throw new UnexpectedValueException('Missing membership contenders.');
            // Exposure is meaningful for the owning layer of a declared class only.
            $exposed = $layer !== null && !$row['edgeEndOnly'] && $views->exposed($name, $view, $layers[$view][$layer]);
            yield [$member, $contenders, $exposed];
        }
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
