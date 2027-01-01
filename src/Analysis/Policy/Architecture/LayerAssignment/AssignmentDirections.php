<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDeclarations;
use UnexpectedValueException;

/**
 * The grant already stores its relation filter. Retain the ordered selection
 * with its canonical root sets and optional reserves, without live evidence.
 *
 * @phpstan-type Selection array{from:string,to:string,roots:non-empty-list<string>,reserve?:string}
 */
final readonly class AssignmentDirections
{
    /**
     * @param Closure(int,int,int):void $reserve
     * @param Closure(int,int):void $bytes
     */
    public function __construct(private Closure $reserve, private Closure $bytes, private MembershipWork $patterns) {}

    /** @return list<Selection> */
    public function project(ViewDeclarations $declarations, LayerPolicy $policy): array
    {
        $uses = $declarations->directionUses;
        if ($uses === []) {
            return [];
        }
        $patterns = $this->overlaps($policy, \count($uses));
        $rows = [];
        foreach ($uses as $use) {
            ($this->bytes)(\strlen($use->from) + \strlen($use->to), 3 + 3 * $patterns);
            $this->roots($declarations, $use->from, $use->roots);
            // The projected row and a possible packed-list resize must fit together.
            ($this->reserve)(1, 3, 1024 + 32 * \count($rows));
            $row = ['from' => $use->from, 'to' => $use->to, 'roots' => $use->roots];
            if ($use->reserve !== null) {
                ($this->bytes)(\strlen($use->reserve), 3);
                $row['reserve'] = $use->reserve;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** Charge the same index and matching work at admission and before the decoder builds its index. */
    private function overlaps(LayerPolicy $policy, int $count): int
    {
        $patterns = 0;
        foreach ($policy->entries() as $entry) {
            ($this->reserve)(1 + \count($entry->targets), 1, 0);
            foreach ($entry->targets as $target) {
                if ($entry->source->isExact() && $target->target->isExact()) {
                    continue;
                }
                ++$patterns;
                ($this->reserve)($count, 1, 0);
                $this->patterns->compilation(\strlen($entry->source->originalString()) + \strlen($target->target->originalString()), $count);
            }
        }

        return $patterns;
    }

    /** @param non-empty-list<string> $paths */
    private function roots(ViewDeclarations $declarations, string $from, array $paths): void
    {
        ($this->reserve)(\count($paths), 3, 0);
        foreach ($paths as $path) {
            ($this->bytes)(\strlen($path), 3);
            $layers = $declarations->requiredRoots->roots[$path] ?? [];
            ($this->reserve)(\count($layers), 1, 0);
            ($this->bytes)(\strlen($from), \count($layers));
            if (!\in_array($from, $layers, true)) {
                throw new UnexpectedValueException('Direction source outside the declared root policy.');
            }
        }
    }

    /**
     * @param list<Selection> $uses
     *
     * @return iterable<list<mixed>>
     */
    public static function records(array $uses): iterable
    {
        foreach ($uses as $index => $use) {
            yield ['directionUse', $index, $use['from'], $use['to'], \count($use['roots']), $use['reserve'] ?? null];
            foreach ($use['roots'] as $path) {
                yield ['value', $path];
            }
        }
    }
}
