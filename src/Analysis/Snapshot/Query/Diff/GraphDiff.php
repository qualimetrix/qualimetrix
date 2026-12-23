<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;

/**
 * @phpstan-import-type Changes from RowDiff
 *
 * @phpstan-type Edge array{source:string, target:string, kind:string, file:string, ordinal:int, line:?int, shape:?string, attributeSite:?string, nestedAnonymous:bool, interfaceExtends:bool}
 * @phpstan-type Declaration array{name:string, kind:string, file:string, ordinal:int, line:int, declaresToString:bool, aliasesTraitMethodAsToString:bool}
 * @phpstan-type Node array{name:string, status:string}
 */
final class GraphDiff
{
    /** @return Changes */
    public static function dependencies(LoadedSnapshot $before, LoadedSnapshot $after, int $limit): array
    {
        return RowDiff::project($before->graph->input->dependencies, $after->graph->input->dependencies, $limit, self::edge(...));
    }

    /** @return Edge */
    private static function edge(Dependency $edge): array
    {
        return [
            'source' => $edge->source->logical->toString(),
            'target' => $edge->targetLogical()->toString(),
            'kind' => $edge->type->value,
            'file' => $edge->source->file->value(),
            'ordinal' => $edge->source->ordinal->value,
            'line' => $edge->location->line(),
            'shape' => $edge->shape?->value,
            'attributeSite' => $edge->attributeSite?->value,
            'nestedAnonymous' => $edge->describesNestedAnonymousClass,
            'interfaceExtends' => $edge->interfaceExtends,
        ];
    }

    /** @return list<Declaration> */
    public static function declarations(LoadedSnapshot $snapshot): array
    {
        $rows = [];
        foreach ($snapshot->graph->input->declarations as $class) {
            $path = $class->declaration;
            $rows[] = [
                'name' => $path->logical->toString(),
                'kind' => $class->type->value,
                'file' => $path->file->value(),
                'ordinal' => $path->ordinal->value,
                'line' => $snapshot->roster['declarationLines'][$path->toCanonical()],
                'declaresToString' => $class->declaresToString,
                'aliasesTraitMethodAsToString' => $class->aliasesTraitMethodAsToString,
            ];
        }

        return $rows;
    }

    /** @return list<Node> */
    public static function nodes(LoadedSnapshot $snapshot): array
    {
        $rows = [];
        foreach ($snapshot->graph->input->canonicalByFold as $fold => $name) {
            $rows[] = ['name' => $name, 'status' => $snapshot->graph->statusByFold[$fold]];
        }

        return $rows;
    }
}
