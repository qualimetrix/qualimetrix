<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use UnexpectedValueException;

/**
 * Compare two admitted publications. All returned strings retain their original bytes.
 *
 * @phpstan-import-type Changes from RowDiff
 *
 * @phpstan-type Side array{id:string, created:int, scope:string, configuration:string, complete:bool, analyzedFiles:int, generatedExcludedFiles:int, excluded:int, failures:int}
 * @phpstan-type Result array{before:Side, after:Side, scopeChanged:bool, configurationChanged:bool, dependencies:Changes, declarations:Changes, nodes:Changes, coverage:Changes, policy:Changes, expansion:Changes, membership:Changes, exposes:Changes, entryCriteria?:Changes, entryOutcomes?:Changes, maxReachWork?:Changes}
 */
final class SnapshotDiff
{
    /** Release the full observation before the caller admits its views. */
    public static function operand(LoadedSnapshot $snapshot): DiffOperand
    {
        return DiffOperand::from($snapshot);
    }

    /**
     * @param (Closure(int):void)|null $checkpoint Shared heap allowance for both operands.
     *
     * @return Result
     */
    public static function compare(DiffOperand $before, DiffOperand $after, int $limit, ?Closure $checkpoint = null): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Snapshot diff requires a positive limit.');
        }
        $diff = new RowDiff($limit, $checkpoint);
        $diff->check();
        $left = self::side($before);
        $right = self::side($after);
        $result = [
            'before' => $left,
            'after' => $right,
            'scopeChanged' => $left['scope'] !== $right['scope'],
            'configurationChanged' => $left['configuration'] !== $right['configuration'],
            'dependencies' => $before->dependencies($after, $diff),
            'declarations' => $diff->rows($before->declarations($diff), $after->declarations($diff)),
            'nodes' => $diff->rows($before->nodes($diff), $after->nodes($diff)),
            'coverage' => $diff->rows(self::coverage($before, $diff), self::coverage($after, $diff)),
        ];
        // Retain only view evidence so its rows can reuse the memory of both graphs.
        $before = $before->assignments;
        $after = $after->assignments;
        gc_mem_caches();
        $diff->check();

        $result += [
            'policy' => $diff->rows(ViewPolicy::declared($before, $diff), ViewPolicy::declared($after, $diff)),
            'expansion' => $diff->rows(ViewPolicy::expansion($before, $diff), ViewPolicy::expansion($after, $diff)),
        ] + ViewMembership::compare($before, $after, $diff) + EntryDiff::compare($before, $after, $diff);
        $diff->check();

        return $result;
    }

    /** @return Side */
    private static function side(DiffOperand $snapshot): array
    {
        $configuration = $snapshot->scope[0];
        if (!\is_string($configuration) || preg_match('/\A[0-9a-f]{64}\z/', $configuration) !== 1) {
            throw new UnexpectedValueException('Invalid configuration fingerprint.');
        }
        $roster = $snapshot->roster;

        return [
            'id' => $snapshot->publication->id,
            'created' => $snapshot->publication->created,
            'scope' => $snapshot->publication->scope,
            'configuration' => $configuration,
            'complete' => $roster['failures'] === [],
            'analyzedFiles' => \count($roster['analyzedFiles']),
            'generatedExcludedFiles' => \count($roster['generatedExcludedFiles']),
            'excluded' => \count($roster['excluded']),
            'failures' => \count($roster['failures']),
        ];
    }

    /** @return list<array{file:string, status:string, failure:?string}> */
    private static function coverage(DiffOperand $snapshot, RowDiff $diff): array
    {
        $rows = [];
        foreach (['analyzedFiles' => 'analyzed', 'generatedExcludedFiles' => 'generated', 'excluded' => 'excluded'] as $key => $status) {
            foreach ($snapshot->roster[$key] as $file) {
                $diff->appending(\count($rows));
                $rows[] = ['file' => $file, 'status' => $status, 'failure' => null];
            }
        }
        foreach ($snapshot->roster['failures'] as [$file, $code]) {
            $diff->appending(\count($rows));
            $rows[] = ['file' => $file, 'status' => 'failed', 'failure' => $code];
        }

        return $rows;
    }
}
