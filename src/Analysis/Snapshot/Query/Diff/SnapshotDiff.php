<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use UnexpectedValueException;

/**
 * Compare two fully verified publications. All returned strings retain their original bytes.
 *
 * @phpstan-import-type Changes from RowDiff
 *
 * @phpstan-type Side array{id:string, created:int, scope:string, configuration:string, complete:bool, analyzedFiles:int, generatedExcludedFiles:int, excluded:int, failures:int}
 * @phpstan-type Result array{before:Side, after:Side, scopeChanged:bool, configurationChanged:bool, dependencies:Changes, declarations:Changes, nodes:Changes, coverage:Changes, policy:Changes, expansion:Changes, membership:Changes, exposes:Changes, entryCriteria?:Changes, entryOutcomes?:Changes, maxReachWork?:Changes}
 */
final class SnapshotDiff
{
    /** @return Result */
    public static function compare(LoadedSnapshot $before, LoadedSnapshot $after, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Snapshot diff requires a positive limit.');
        }
        $left = self::side($before);
        $right = self::side($after);
        $result = [
            'before' => $left,
            'after' => $right,
            'scopeChanged' => $left['scope'] !== $right['scope'],
            'configurationChanged' => $left['configuration'] !== $right['configuration'],
            'dependencies' => GraphDiff::dependencies($before, $after, $limit),
            'declarations' => RowDiff::rows(GraphDiff::declarations($before), GraphDiff::declarations($after), $limit),
            'nodes' => RowDiff::rows(GraphDiff::nodes($before), GraphDiff::nodes($after), $limit),
            'coverage' => RowDiff::rows(self::coverage($before), self::coverage($after), $limit),
        ];
        // Retain only view evidence so its rows can reuse the memory of both graphs.
        $before = $before->assignments;
        $after = $after->assignments;
        if ($before->equivalentTo($after)) {
            return $result + ['policy' => RowDiff::EMPTY, 'expansion' => RowDiff::EMPTY, 'membership' => RowDiff::EMPTY, 'exposes' => RowDiff::EMPTY];
        }

        return $result + [
            'policy' => RowDiff::rows(ViewPolicy::declared($before), ViewPolicy::declared($after), $limit),
            'expansion' => RowDiff::rows(ViewPolicy::expansion($before), ViewPolicy::expansion($after), $limit),
        ] + ViewMembership::compare($before, $after, $limit) + EntryDiff::compare($before, $after, $limit);
    }

    /** @return Side */
    private static function side(LoadedSnapshot $snapshot): array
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
    private static function coverage(LoadedSnapshot $snapshot): array
    {
        $rows = [];
        foreach (['analyzedFiles' => 'analyzed', 'generatedExcludedFiles' => 'generated', 'excluded' => 'excluded'] as $key => $status) {
            foreach ($snapshot->roster[$key] as $file) {
                $rows[] = ['file' => $file, 'status' => $status, 'failure' => null];
            }
        }
        foreach ($snapshot->roster['failures'] as [$file, $code]) {
            $rows[] = ['file' => $file, 'status' => 'failed', 'failure' => $code];
        }

        return $rows;
    }
}
