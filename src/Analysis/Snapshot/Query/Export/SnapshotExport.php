<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Export;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use UnexpectedValueException;

/**
 * Public facts in recorded order. Only published paths and measured lines may cross the roster boundary.
 *
 * @phpstan-import-type Summary from SnapshotSelection
 *
 * @phpstan-type Coverage array{analyzedFiles:list<string>,generatedExcludedFiles:list<string>,excluded:list<string>}
 * @phpstan-type Node array{name:string,observedName:?string,status:'declared'|'external'|'unresolved',declaration:?string,kind:?string,file:?string,line:?int,declaresToString:?bool,aliasesTraitMethodAsToString:?bool}
 * @phpstan-type Edge array{source:string,target:string,sourceDeclaration:string,observedSource:string,observedTarget:string,shape:?string,attributeSite:?string,describesNestedAnonymousClass:bool,interfaceExtends:bool,sites:array{array{file:string,line:int,kind:string}}}
 * @phpstan-type View array{name:string,metadata:array<string,mixed>,policy:array<string,mixed>,definitions:list<array<string,mixed>>}
 * @phpstan-type Export array{scope:string,complete:bool,failures:list<array{string,string}>,coverage:Coverage,views:list<string>,viewDetails:iterable<View>,assignments:iterable<array<string,mixed>>,nodes:iterable<Node>,edges:iterable<Edge>,maxReachWork?:int,entryCriteria?:list<array<string,mixed>>,entryOutcomes?:iterable<array{name:string,outcomes:string}>}
 */
final class SnapshotExport
{
    /**
     * @param Summary $summary
     * @param array{declarationLines:array<string,int>,analyzedFiles:list<string>,generatedExcludedFiles:list<string>,excluded:list<string>,...} $roster
     *
     * @return Export
     */
    public static function project(GraphObservation $graph, AssignmentRead $assignments, array $summary, array $roster): array
    {
        $export = [
            'scope' => $summary['scope'],
            'complete' => $summary['complete'],
            'failures' => $summary['failures'],
            'coverage' => [
                'analyzedFiles' => $roster['analyzedFiles'],
                'generatedExcludedFiles' => $roster['generatedExcludedFiles'],
                'excluded' => $roster['excluded'],
            ],
            'views' => $summary['views'],
            'viewDetails' => self::views($assignments),
            'assignments' => $assignments->assignments(),
            'nodes' => self::nodes($graph, $roster['declarationLines']),
            'edges' => self::edges($graph),
        ];
        $criteria = $assignments->entryCriteria();
        $work = $assignments->maxReachWork();
        if ($work > 0 && ($work !== ReachWork::DEFAULT_LIMIT || $criteria !== [] || self::hasBans($assignments))) {
            $export['maxReachWork'] = $work;
        }
        if ($criteria !== []) {
            $export['entryCriteria'] = $criteria;
            $export['entryOutcomes'] = self::outcomes($assignments);
        }

        return $export;
    }

    private static function hasBans(AssignmentRead $assignments): bool
    {
        foreach ($assignments->viewNames() as $view) {
            if ($assignments->policy($view)['forbidReach'] !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<array{name:string,outcomes:string}> */
    private static function outcomes(AssignmentRead $assignments): iterable
    {
        foreach ($assignments->entryOutcomes() as $name => $outcomes) {
            yield compact('name', 'outcomes');
        }
    }

    /** @return iterable<View> */
    private static function views(AssignmentRead $assignments): iterable
    {
        foreach ($assignments->viewNames() as $name) {
            $policy = array_filter(
                $assignments->policy($name),
                static fn(mixed $value, string $field): bool => $value !== [] || !\in_array($field, ['forbidReach', 'requiredRoots', 'requiredRootExceptions', 'directionUses'], true),
                \ARRAY_FILTER_USE_BOTH,
            );
            yield [
                'name' => $name,
                'metadata' => $assignments->metadata($name),
                'policy' => $policy,
                'definitions' => $assignments->definitions($name),
            ];
        }
    }

    /**
     * Keep each physical declaration, even when several share a logical name.
     *
     * @param array<string,int> $lines
     *
     * @return iterable<Node>
     */
    public static function nodes(GraphObservation $graph, array $lines): iterable
    {
        foreach ($graph->input->declarations as $fact) {
            $path = $fact->declaration;
            $key = $path->toCanonical();
            $name = $path->logical->toString();
            yield [
                'name' => QuestionNames::canonical($graph->input->canonicalByFold, $name),
                'observedName' => $name,
                'status' => 'declared',
                'declaration' => $key,
                'kind' => $fact->type->value,
                'file' => $path->file->value(),
                'line' => $lines[$key] ?? throw new UnexpectedValueException('Missing snapshot declaration line.'),
                'declaresToString' => $fact->declaresToString,
                'aliasesTraitMethodAsToString' => $fact->aliasesTraitMethodAsToString,
            ];
        }
        foreach ($graph->statusByFold as $fold => $status) {
            if ($status === 'declared') {
                continue;
            }
            $name = $graph->input->canonicalByFold[$fold];
            yield [
                'name' => $name,
                'observedName' => null,
                'status' => $status,
                'declaration' => null,
                'kind' => null,
                'file' => null,
                'line' => null,
                'declaresToString' => null,
                'aliasesTraitMethodAsToString' => null,
            ];
        }
    }

    /** @return iterable<Edge> One occurrence per row preserves repeated sites and distinct shapes. */
    public static function edges(GraphObservation $graph): iterable
    {
        $names = $graph->input->canonicalByFold;
        foreach ($graph->input->dependencies as $edge) {
            $source = $edge->sourceLogical()->toString();
            $target = $edge->targetLogical()->toString();
            yield [
                'source' => QuestionNames::canonical($names, $source),
                'target' => QuestionNames::canonical($names, $target),
                'sourceDeclaration' => $edge->source->toCanonical(),
                'observedSource' => $source,
                'observedTarget' => $target,
                'shape' => $edge->shape?->value,
                'attributeSite' => $edge->attributeSite?->value,
                'describesNestedAnonymousClass' => $edge->describesNestedAnonymousClass,
                'interfaceExtends' => $edge->interfaceExtends,
                'sites' => [[
                    'file' => $edge->source->file->value(),
                    'line' => $edge->location->line() ?? throw new UnexpectedValueException('Missing snapshot dependency line.'),
                    'kind' => $edge->type->value,
                ]],
            ];
        }
    }
}
