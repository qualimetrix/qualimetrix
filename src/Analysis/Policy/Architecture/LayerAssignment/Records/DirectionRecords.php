<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;

/** Reconstruct policy only. The enclosing view owns grants and root membership. */
final class DirectionRecords
{
    /** @return list<DirectionUse> */
    public static function decode(AssignmentInput $input, int $count): array
    {
        $uses = $seen = [];
        for ($i = 0; $i < $count; ++$i) {
            $use = self::selection($input, $i);
            $input->work->checkMemory(\strlen($use->from) + \strlen($use->to) + 128);
            $pair = $use->from . ':' . $use->to;
            AssignmentInput::fresh($seen, $pair);
            $input->work->growing($i);
            $seen[$pair] = true;
            $input->work->appending($i);
            $uses[] = $use;
        }

        return $uses;
    }

    private static function selection(AssignmentInput $input, int $position): DirectionUse
    {
        [, $index, $from, $to, $width, $reserve] = $input->read('directionUse', 5);
        AssignmentInput::same($index, $position);
        $from = $input->text($from);
        $to = $input->text($to);
        AssignmentInput::same(preg_match('/^[a-z][a-z0-9_-]*$/D', $from), 1);
        AssignmentInput::same(preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $to), 1);
        AssignmentInput::same($from === $to, false);

        $reason = $reserve === null ? null : PolicyValues::reason($input, $reserve);
        $paths = PolicyValues::orderedValues($input, $width);
        $input->work->checkMemory(512);

        return new DirectionUse($from, $to, $paths, $reason);
    }
}
