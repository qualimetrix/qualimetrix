<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use UnexpectedValueException;

/** Retain declarations only. Writers and live judgements belong to the run. */
final class AssignmentRoots
{
    /**
     * @param Closure(int,int,int):void $reserve
     * @param Closure(int,int):void $bytes
     *
     * @return array{requiredRoots:array<string,non-empty-list<string>>,requiredRootExceptions:array<string,string>}
     */
    public static function project(RequiredRoots $policy, Closure $reserve, Closure $bytes): array
    {
        // Project once and compare with the live and replayed definitions.
        $reserve(\count($policy->roots) + \count($policy->exceptions), 3, 0);
        foreach ($policy->roots as $path => $layers) {
            $bytes(\strlen((string) $path), 3);
            $reserve(\count($layers), 3, 0);
            foreach ($layers as $layer) {
                $bytes(\strlen($layer), 3);
            }
        }
        foreach ($policy->exceptions as $file => $reason) {
            // Each parent lookup can copy and hash nearly the whole path.
            $parents = substr_count($file, '/');
            $reserve($parents, 1, 2 * \strlen($file));
            $bytes(\strlen($reason), 3);
            $bytes(\strlen($file), 3 + 2 * $parents);
            if ($policy->deepestRoot($file) === null) {
                throw new UnexpectedValueException('Root exception outside the declared directories.');
            }
        }

        return ['requiredRoots' => $policy->roots, 'requiredRootExceptions' => $policy->exceptions];
    }

    /**
     * @param array<string,non-empty-list<string>> $roots
     * @param array<string,string> $exceptions
     *
     * @return iterable<list<mixed>>
     */
    public static function records(array $roots, array $exceptions): iterable
    {
        foreach ($roots as $path => $layers) {
            yield ['requiredRoot', (string) $path, \count($layers)];
            foreach ($layers as $layer) {
                yield ['value', $layer];
            }
        }
        foreach ($exceptions as $file => $reason) {
            yield ['requiredRootException', $file, $reason];
        }
    }
}
