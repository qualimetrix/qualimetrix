<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology;

use LogicException;

final class CycleComponent
{
    public readonly string $digest;
    private ?ReturnPaths $paths = null;

    /**
     * @param non-empty-list<string> $members Sorted by group name.
     * @param array<string, array<string, Direction>> $directions Sorted internal transitions only.
     */
    public function __construct(public readonly array $members, private readonly array $directions)
    {
        $hash = hash_init('sha256');
        foreach ($directions as $row) {
            foreach ($row as $direction) {
                hash_update($hash, serialize($direction));
            }
        }
        $this->digest = hash_final($hash);
    }

    public function contains(string $from, string $to): bool
    {
        return isset($this->directions[$from][$to]);
    }

    public function direction(string $from, string $to): Direction
    {
        return $this->directions[$from][$to] ?? throw new LogicException('Expected an internal direction.');
    }

    /** @return list<Direction> */
    public function returnPath(string $from, string $to): array
    {
        $this->direction($from, $to);
        if (isset($this->directions[$to][$from])) {
            return [$this->directions[$to][$from]];
        }
        $paths = $this->paths ??= new ReturnPaths($this->members[0], $this->directions);
        $result = [];
        foreach ($paths->route($to, $from) as [$start, $end]) {
            $result[] = $this->directions[$start][$end];
        }

        return $result;
    }
}
