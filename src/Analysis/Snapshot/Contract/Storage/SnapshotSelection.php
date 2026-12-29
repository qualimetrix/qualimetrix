<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\SnapshotSummary;
use Qualimetrix\Analysis\Snapshot\Format\StoredSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\Export\SnapshotExport;
use Qualimetrix\Analysis\Snapshot\Query\Questions;
use Qualimetrix\Core\Path\RelativePath;

/**
 * One answer source. Private installation and discovery proofs stay inside Snapshot.
 *
 * @phpstan-type Summary array{id:string,created:int,status:string,scope:string,complete:bool,files:int,declarations:int,dependencies:int,views:list<string>,failures:list<array{string,string}>,pin:?string,reason?:string,warning?:string}
 *
 * @phpstan-import-type Export from SnapshotExport
 * @phpstan-import-type Node from SnapshotExport
 * @phpstan-import-type Edge from SnapshotExport
 * @phpstan-import-type Coverage from SnapshotExport
 */
final readonly class SnapshotSelection
{
    /** @param Summary $summary */
    public function __construct(public array $summary, private LoadedSnapshot|AnalysisObservation|StoredSnapshot $snapshot) {}

    private function loaded(): LoadedSnapshot|AnalysisObservation
    {
        return $this->snapshot instanceof StoredSnapshot ? $this->snapshot->graph() : $this->snapshot;
    }

    /** @return Summary */
    public static function createdSummary(Publication $publication, AnalysisObservation $snapshot, ?string $maintenanceWarning): array
    {
        $summary = SnapshotSummary::describe($publication, $snapshot);
        if ($maintenanceWarning !== null) {
            $summary['warning'] = 'Snapshot cleanup was incomplete.';
        }

        return $summary;
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    public function ask(string $question, array $arguments, int $limit): array
    {
        $snapshot = $this->loaded();

        return Questions::ask(
            $snapshot->graph,
            $snapshot->assignments,
            $question,
            $arguments,
            $limit,
            [
                'complete' => $this->summary['complete'],
                'declarationLines' => $snapshot instanceof LoadedSnapshot ? $snapshot->roster['declarationLines'] : $snapshot->roster->declarationLines,
            ],
        );
    }

    public function graph(): DependencyGraphInterface
    {
        return $this->loaded()->graph->graph();
    }

    /** @return Export */
    public function export(): array
    {
        $snapshot = $this->loaded();

        return SnapshotExport::project($snapshot->graph, $snapshot->assignments, $this->summary, self::roster($snapshot));
    }

    /** @return array{coverage:Coverage,nodes:iterable<Node>,edges:iterable<Edge>} */
    public function graphExport(): array
    {
        $snapshot = $this->loaded();
        $roster = self::roster($snapshot);
        $lines = $roster['declarationLines'];
        unset($roster['declarationLines']);

        return [
            'coverage' => $roster,
            'nodes' => SnapshotExport::nodes($snapshot->graph, $lines),
            'edges' => SnapshotExport::edges($snapshot->graph),
        ];
    }

    /** @return array{declarationLines:array<string,int>,analyzedFiles:list<string>,generatedExcludedFiles:list<string>,excluded:list<string>} */
    private static function roster(LoadedSnapshot|AnalysisObservation $snapshot): array
    {
        $loaded = $snapshot instanceof LoadedSnapshot;
        $coverage = $loaded ? $snapshot->roster : $snapshot->roster->coverage;

        return [
            'declarationLines' => $loaded ? $snapshot->roster['declarationLines'] : $snapshot->roster->declarationLines,
            'analyzedFiles' => $loaded ? $coverage['analyzedFiles'] : self::paths($coverage['analyzedFiles']),
            'generatedExcludedFiles' => $loaded ? $coverage['generatedExcludedFiles'] : self::paths($coverage['generatedExcludedFiles']),
            'excluded' => $loaded ? $coverage['excluded'] : self::paths($coverage['excluded']),
        ];
    }

    /**
     * @param list<RelativePath> $paths
     *
     * @return list<string>
     */
    private static function paths(array $paths): array
    {
        return array_map(static fn(RelativePath $path): string => $path->value(), $paths);
    }
}
