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
     * @param (Closure(string,int):string)|null $stored
     */
    public function __construct(public array $criteria, array $clauses, array $declarations, public int $maxReachWork, ?Closure $checkpoint = null, ?Closure $stored = null)
    {
        $outcomes = [];
        $checkpoint?->__invoke(80 * \count($declarations));
        ksort($declarations, \SORT_STRING);
        foreach ($declarations as $name => $context) {
            $checkpoint?->__invoke(\count($clauses) + 80 * \count($outcomes));
            $outcomes[$name] = $stored?->__invoke($name, \count($clauses))
                ?? LayerCriteriaMatcher::entryOutcomes($context ?? throw new UnexpectedValueException('Missing entry context.'), $clauses);
        }
        $this->outcomes = $outcomes;
    }

    /**
     * @param array<string,string> $outcomes
     *
     * @return iterable<list<mixed>>
     */
    public static function records(array $outcomes): iterable
    {
        foreach ($outcomes as $name => $answers) {
            yield ['entryClass', $name];
            // Keep the raw name separate and leave framing space below the 64 KiB line limit.
            for ($offset = 0; $offset < \strlen($answers); $offset += self::CHUNK_BYTES) {
                yield ['entryOutcomes', $offset, substr($answers, $offset, self::CHUNK_BYTES)];
            }
        }
    }
}
