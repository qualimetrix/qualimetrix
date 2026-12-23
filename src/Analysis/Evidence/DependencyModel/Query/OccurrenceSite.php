<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/** @phpstan-type Site array{from: string, to: string, file: string, line: int, kind: string} */
final class OccurrenceSite
{
    /** @return Site */
    public static function project(Dependency $edge): array
    {
        return [
            'from' => $edge->sourceLogical()->toString(),
            'to' => $edge->targetLogical()->toString(),
            'file' => $edge->source->file->value(),
            'line' => $edge->location->line() ?? throw new LogicException('Missing observed line.'),
            'kind' => $edge->type->value,
        ];
    }

    public static function compare(Dependency $a, Dependency $b): int
    {
        foreach ([
            strcmp($a->sourceLogical()->toString(), $b->sourceLogical()->toString()),
            strcmp($a->targetLogical()->toString(), $b->targetLogical()->toString()),
            strcmp($a->source->file->value(), $b->source->file->value()),
            $a->location->line() <=> $b->location->line(),
            strcmp($a->type->value, $b->type->value),
        ] as $order) {
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }
}
