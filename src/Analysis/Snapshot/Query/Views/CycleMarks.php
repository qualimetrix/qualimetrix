<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Views;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;

final class CycleMarks
{
    /** @var array<string,array<string,array<string,true>>> */
    private array $marks = [];

    /**
     * @param array<string,mixed> $policy
     *
     * @return iterable<array{string,string,list<string>|null}>
     */
    public static function directions(array $policy): iterable
    {
        foreach ($policy['allow'] as $entry) {
            foreach ($entry['targets'] as $target) {
                if ($target['allowCycle'] === true) {
                    yield [$entry['source'], $target['target'], $target['relations']];
                }
            }
        }
    }

    public function add(string $from, string $to, ?DependencyType $relation): void
    {
        $this->marks[$from][$to][$relation->value ?? '*'] = true;
    }

    public static function forView(AssignmentRead $facts, string $view): self
    {
        $marks = new self();
        foreach (self::directions($facts->policy($view)) as [$source, $target, $relations]) {
            foreach ($relations ?? [null] as $kind) {
                $marks->add($source, $target, $kind === null ? null : DependencyType::from($kind));
            }
        }

        return $marks;
    }

    public function allows(string $from, string $to, string $kind): bool
    {
        return isset($this->marks[$from][$to]['*']) || isset($this->marks[$from][$to][$kind]);
    }
}
