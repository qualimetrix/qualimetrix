<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\StoredViews;

/**
 * Drop installation proofs and per-file parser outcomes before admitting the view answers.
 *
 * @phpstan-import-type Changes from RowDiff
 *
 * @phpstan-type Edge array{source:string, target:string, kind:string, file:string, ordinal:int, line:?int, shape:?string, attributeSite:?string, nestedAnonymous:bool, interfaceExtends:bool}
 * @phpstan-type Declaration array{name:string, kind:string, file:string, ordinal:int, line:int, declaresToString:bool, aliasesTraitMethodAsToString:bool}
 * @phpstan-type Node array{name:string, status:string}
 */
final readonly class DiffOperand
{
    /**
     * @param list<mixed> $scope
     * @param array<string,string> $statusByFold
     * @param array{declarationLines:array<string,int>,analyzedFiles:list<string>,generatedExcludedFiles:list<string>,excluded:list<string>,failures:list<array{string,string}>} $roster
     */
    public function __construct(
        public Publication $publication,
        public array $scope,
        public array $roster,
        public GraphInputEvidence $input,
        public array $statusByFold,
        public AssignmentRead $assignments,
    ) {}

    public static function from(LoadedSnapshot $snapshot): self
    {
        $roster = $snapshot->roster;

        return new self($snapshot->publication, $snapshot->scope, [
            'declarationLines' => $roster['declarationLines'],
            'analyzedFiles' => $roster['analyzedFiles'],
            'generatedExcludedFiles' => $roster['generatedExcludedFiles'],
            'excluded' => $roster['excluded'],
            'failures' => $roster['failures'],
        ], $snapshot->graph->input, $snapshot->graph->statusByFold, $snapshot->assignments);
    }

    public function admitted(): self
    {
        if ($this->assignments instanceof StoredViews) {
            $this->assignments->admit();
        }

        return $this;
    }

    /** @return Changes */
    public function dependencies(self $after, RowDiff $diff): array
    {
        return $diff->project($this->input->dependencies, $after->input->dependencies, self::edge(...));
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
    public function declarations(RowDiff $diff): array
    {
        $rows = [];
        foreach ($this->input->declarations as $class) {
            $path = $class->declaration;
            $diff->appending(\count($rows));
            $rows[] = [
                'name' => $path->logical->toString(),
                'kind' => $class->type->value,
                'file' => $path->file->value(),
                'ordinal' => $path->ordinal->value,
                'line' => $this->roster['declarationLines'][$path->toCanonical()],
                'declaresToString' => $class->declaresToString,
                'aliasesTraitMethodAsToString' => $class->aliasesTraitMethodAsToString,
            ];
        }

        return $rows;
    }

    /** @return list<Node> */
    public function nodes(RowDiff $diff): array
    {
        $rows = [];
        foreach ($this->input->canonicalByFold as $fold => $name) {
            $diff->appending(\count($rows));
            $rows[] = ['name' => $name, 'status' => $this->statusByFold[$fold]];
        }

        return $rows;
    }
}
