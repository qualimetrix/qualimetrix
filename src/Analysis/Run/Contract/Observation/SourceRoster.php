<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Core\Path\RelativePath;

/**
 * Private capture evidence. Never publish physical routes or parser proofs in reports.
 * A compact candidate is an outcome index. Its link bit selects the second
 * pass target (first for regular files); the other target is false.
 *
 * @phpstan-type Binding array{canonicalPath:string, device:int, inode:int, size:int, mtime:int, ctime:int}
 * @phpstan-type Candidate array{input:string, walkName:string, published:string, linkFlags:array{bool,bool}, regularTarget:string|false, linkTarget:string|false, decision:string, binding:Binding|null}
 * @phpstan-type Selection array{policy:string, problem:?string, candidates:list<int|Candidate>, winnerLinks:string, roots:list<array{string,string}>, addresses:?array<string,string>, links:?array<string,bool>, skips:list<array{string,string,bool,string|false}>, skippedEntries:list<array{string,string}>, namedExcluded:list<RelativePath>, selectorVerdicts:list<ExcludeSelectorVerdict>, missingByPaths:list<RelativePath>, unlistableOutside:list<RelativePath>, hiddenOutsideDirectories:list<RelativePath>, namedFilesOnly:bool, generatedExcluded:int, unlistableOutsideRoot:?string, missingBeyondRoot:int, removedCode:?RemovedCodeNamespaces}
 * @phpstan-type Evidence array{outcomes:list<SourceOutcome>, removedPaths:list<string>, inspectionFailures:list<string>}
 * @phpstan-type Coverage array{analyzedFiles:list<RelativePath>, generatedExcludedFiles:list<RelativePath>, excluded:list<RelativePath>, failures:list<array{string,string}>}
 */
final readonly class SourceRoster
{
    public int $retries;
    public bool $reusable;

    /**
     * @param array<string, int> $declarationLines
     * @param Evidence $evidence
     * @param Coverage $coverage
     * @param Selection $selection
     */
    public function __construct(
        public array $declarationLines,
        public array $evidence,
        public array $coverage,
        public array $selection,
        public ProjectScopeJudgement $scope,
    ) {
        $this->retries = \count($evidence['removedPaths']);
        // PreparedSelection only compacts a complete proof after checking every winner.
        $this->reusable = $selection['problem'] === null && $selection['addresses'] !== null
            && $this->retries === 0 && $evidence['inspectionFailures'] === [];
    }
}
