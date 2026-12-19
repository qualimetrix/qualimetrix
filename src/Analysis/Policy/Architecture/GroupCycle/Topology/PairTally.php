<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/** Several recorded sites or kinds can witness the same logical class pair. */
final class PairTally
{
    /** @var array<string, true> */
    private array $pairs = [];

    /** @var array{string,string,string,string,int,string,string,string} */
    private array $first;

    public function record(Dependency $dependency): void
    {
        $source = $dependency->sourceLogical();
        $target = $dependency->targetLogical();
        $pair = [$source->toCanonical(), $target->toCanonical()];
        $this->pairs[serialize($pair)] = true;
        $key = [
            ...$pair,
            $dependency->type->value,
            'file:' . ($dependency->location->file()?->value() ?? ''),
            $dependency->location->line() ?? 0,
            $dependency->source->toCanonical(),
            $source->toString(),
            $target->toString(),
        ];
        if (!isset($this->first) || $key < $this->first) {
            $this->first = $key;
        }
    }

    public function direction(string $from, string $to): Direction
    {
        [, , $kind, $file, $line, , $source, $target] = $this->first;

        return new Direction($from, $to, \count($this->pairs), \sprintf(
            '%s → %s (%s, %s:%d)',
            $source,
            $target,
            $kind,
            substr($file, 5),
            $line,
        ));
    }
}
