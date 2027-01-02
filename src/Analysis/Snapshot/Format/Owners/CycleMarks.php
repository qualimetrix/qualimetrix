<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;

final class CycleMarks
{
    /** @var array<string,array<string,array<string,true>>> */
    private array $marks = [];

    /** @return iterable<array{string,string,list<string>|null}> */
    public static function directions(AssignmentRead $facts, string $view): iterable
    {
        foreach ($facts->policy($view)['allow'] as $entry) {
            foreach ($entry['targets'] as $target) {
                if ($target['allowCycle'] === true) {
                    yield [$entry['source'], $target['target'], $target['relations']];
                }
            }
        }
    }

    /** @param list<string>|null $relations */
    public function add(string $from, string $to, ?array $relations): void
    {
        foreach ($relations ?? ['*'] as $kind) {
            $this->marks[$from][$to][$kind] = true;
        }
    }

    public function allows(string $from, string $to, string $kind): bool
    {
        return isset($this->marks[$from][$to]['*']) || isset($this->marks[$from][$to][$kind]);
    }
}
