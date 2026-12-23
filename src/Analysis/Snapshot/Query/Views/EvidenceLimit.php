<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Views;

use Closure;
use InvalidArgumentException;

/**
 * @phpstan-type Names array{items:list<string>,omitted:int}
 * @phpstan-type Criteria array{items:list<array{kind:string,value:string}>,omitted:int}
 */
final readonly class EvidenceLimit
{
    public function __construct(public int $limit)
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('A view query requires a positive limit.');
        }
    }

    /**
     * @template T
     * @template R
     *
     * @param list<T> $values
     * @param Closure(T, int):R $project
     *
     * @return array{items:list<R>,omitted:int}
     */
    public function project(array $values, Closure $project): array
    {
        $items = [];
        foreach ($values as $index => $value) {
            if ($index >= $this->limit) {
                break;
            }
            $items[] = $project($value, $index);
        }

        return ['items' => $items, 'omitted' => \count($values) - \count($items)];
    }

    /**
     * @param list<string> $names
     *
     * @return Names
     */
    public function names(array $names): array
    {
        return ['items' => \array_slice($names, 0, $this->limit), 'omitted' => max(0, \count($names) - $this->limit)];
    }

    /**
     * @param list<array<string,mixed>> $criteria
     *
     * @return Criteria
     */
    public function criteria(array $criteria): array
    {
        return $this->project($criteria, static fn(array $criterion): array => [
            'kind' => $criterion['kind'],
            'value' => $criterion['value'],
        ]);
    }
}
