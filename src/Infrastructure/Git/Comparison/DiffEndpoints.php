<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Closure;
use Qualimetrix\Infrastructure\Git\GitScopeRefusedException;

/** Freeze the commit operands shared by the listing and evidence reads. */
final readonly class DiffEndpoints
{
    /** @param list<string> $arguments */
    private function __construct(
        public string $scope,
        public array $arguments,
        public bool $workingTree,
    ) {}

    /** @param Closure(string): string $commit */
    public static function resolve(string $scope, Closure $commit): self
    {
        if ($scope === 'staged') {
            return new self($scope, ['--cached', $commit('HEAD')], false);
        }

        if ($scope === 'HEAD') {
            return new self($scope, [$commit('HEAD')], true);
        }

        return self::range($scope, $commit);
    }

    /** @param Closure(string): string $commit */
    private static function range(string $scope, Closure $commit): self
    {
        $separator = str_contains($scope, '...') ? '...' : '..';
        $references = str_contains($scope, '..') ? explode($separator, $scope) : [$scope, 'HEAD'];
        if (\count($references) !== 2) {
            throw GitScopeRefusedException::notATwoEndpointRange($scope, \count($references));
        }

        [$left, $right] = $references;
        $left = $left === '' && $scope !== '' ? 'HEAD' : $left;
        $right = $right === '' ? 'HEAD' : $right;
        $from = $commit($left);
        $to = $left === $right ? $from : $commit($right);

        return new self($scope, [$from . $separator . $to], false);
    }
}
