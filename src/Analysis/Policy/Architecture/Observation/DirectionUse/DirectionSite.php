<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

/**
 * The logical names determine rank before the physical declaration.
 * The report carries the declaration and the target's display spelling.
 *
 * @phpstan-type Site array{declaration:string,target:string,file:string,line:int,kind:string}
 */
final readonly class DirectionSite
{
    public int $cost;

    /** @param Site $details */
    public function __construct(private string $from, private string $to, public array $details)
    {
        $this->cost = 512 + 6 * (\strlen($details['declaration']) + \strlen($details['target'])
            + \strlen($details['file']) + \strlen($details['kind']));
    }

    public function precedes(self $other): bool
    {
        $left = $this->details;
        $right = $other->details;
        foreach ([
            strcmp($this->from, $other->from),
            strcmp($this->to, $other->to),
            strcmp($left['declaration'], $right['declaration']),
            strcmp($left['file'], $right['file']),
            $left['line'] <=> $right['line'],
            strcmp($left['kind'], $right['kind']),
        ] as $result) {
            if ($result !== 0) {
                return $result < 0;
            }
        }
        return false;
    }
}
