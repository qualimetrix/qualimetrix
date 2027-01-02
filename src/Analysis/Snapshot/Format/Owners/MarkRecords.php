<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Owners;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Snapshot\Query\Views\CycleMarks;
use UnexpectedValueException;

final class MarkRecords
{
    private string $source;
    private string $target;

    public function __construct(public readonly CycleMarks $marks = new CycleMarks()) {}

    /** @param list<mixed> $row */
    public function accept(array $row, int $position): void
    {
        $tag = ['from', 'to', 'relations'][$position % 3];
        if (\count($row) !== 2 || $row[0] !== $tag) {
            throw new UnexpectedValueException('Invalid owner mark.');
        }
        if ($tag === 'relations') {
            $this->relations($row[1]);
        } elseif (!\is_string($row[1]) || !self::exactEndpoint($row[1])) {
            throw new UnexpectedValueException('Invalid marked endpoint.');
        } elseif ($tag === 'from') {
            $this->source = $row[1];
        } else {
            $this->target = $row[1];
        }
    }

    private static function exactEndpoint(string $name): bool
    {
        // A missing instance has only been checked as an exact selector against a template.
        return preg_match('/\A[A-Za-z]/', $name) === 1 && strpbrk($name, '*?') === false
            && strpbrk(str_replace(['\\\\', '\\{', '\\}', '\\['], '', $name), '{}[') === false;
    }

    private function relations(mixed $relations): void
    {
        if ($relations === null) {
            $this->marks->add($this->source, $this->target, null);

            return;
        }
        if (!\is_array($relations) || $relations === [] || \count($relations) > \count(DependencyType::cases())) {
            throw new UnexpectedValueException('Invalid mark relations.');
        }
        $seen = [];
        foreach ($relations as $kind) {
            $relation = \is_string($kind) ? DependencyType::tryFrom($kind) : null;
            if ($relation === null || isset($seen[$relation->value])) {
                throw new UnexpectedValueException('Invalid mark relation.');
            }
            $seen[$relation->value] = true;
            $this->marks->add($this->source, $this->target, $relation);
        }
    }
}
