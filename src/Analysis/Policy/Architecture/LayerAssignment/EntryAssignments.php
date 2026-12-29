<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use UnexpectedValueException;

/** Retain only the public projection and one compact row per declaration. */
final readonly class EntryAssignments
{
    public const int CHUNK_BYTES = 32768;

    /** @var array<string,string> */
    public array $outcomes;

    /**
     * @param list<array{membership:array<string,mixed>,exclude:array<string,mixed>|null}> $criteria
     * @param list<MembershipSpec> $clauses
     * @param array<string,ClassContext|null> $declarations
     * @param (Closure(int):void)|null $checkpoint
     */
    public function __construct(public array $criteria, array $clauses, array $declarations, public int $maxReachWork, ?Closure $checkpoint = null)
    {
        $outcomes = [];
        $checkpoint?->__invoke(72 * \count($declarations));
        ksort($declarations, \SORT_STRING);
        foreach ($declarations as $name => $context) {
            $size = \count($outcomes);
            $checkpoint?->__invoke(\count($clauses) + (($size & ($size - 1)) === 0 ? 72 * $size : 0));
            $outcomes[$name] = LayerCriteriaMatcher::entryOutcomes($context ?? throw new UnexpectedValueException('Missing entry context.'), $clauses);
        }
        $this->outcomes = $outcomes;
    }
}
