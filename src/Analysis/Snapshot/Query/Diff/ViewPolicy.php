<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use UnexpectedValueException;

/**
 * Keep ordered alternatives, including duplicates, as individually limitable facts.
 *
 * @phpstan-type Field array{view:string, layer:?string, field:string, value:string|int|bool|null}
 */
final class ViewPolicy
{
    /** @return list<Field> */
    public static function declared(AssignmentRead $views, RowDiff $diff): array
    {
        $rows = [];
        foreach ($views->viewNames() as $view) {
            $diff->check();
            $policy = $views->policy($view);
            foreach (['coverage', 'acyclic', 'refines', 'allow'] as $field) {
                self::fields($diff, $rows, $view, null, $field, $policy[$field]);
            }
            foreach ($policy['forbidReach'] as $position => $ban) {
                self::fields($diff, $rows, $view, null, "forbidReach[$position]", $ban);
            }
            foreach ($policy['directionUses'] as $position => $direction) {
                self::fields($diff, $rows, $view, null, "directionUses[$position]", $direction);
            }
            foreach (['requiredRoots' => 'layers', 'requiredRootExceptions' => 'reason'] as $field => $key) {
                $position = 0;
                foreach ($policy[$field] as $path => $value) {
                    self::fields($diff, $rows, $view, null, "{$field}[$position]", ['path' => (string) $path, $key => $value]);
                    ++$position;
                }
            }
            foreach ($policy['entries'] as $position => $entry) {
                self::fields($diff, $rows, $view, $entry['name'], "entries[$position]", $entry);
            }
        }

        return $rows;
    }

    /** @return list<Field> */
    public static function expansion(AssignmentRead $views, RowDiff $diff): array
    {
        $rows = [];
        foreach ($views->viewNames() as $view) {
            $diff->check();
            $facts = $views->metadata($view) + $views->policy($view);
            foreach (['provisional', 'provenAcyclic', 'emptyTemplates', 'absorbedBindings'] as $field) {
                self::fields($diff, $rows, $view, null, $field, $facts[$field]);
            }
            $diff->check(2048 * \count($facts['layers']));
            foreach ($views->definitions($view) as $position => $layer) {
                if ($layer['name'] !== $layer['declaration']) {
                    self::fields($diff, $rows, $view, $layer['name'], "layers[$position]", $layer);
                }
            }
        }

        return $rows;
    }

    /** @param list<Field> $rows */
    private static function fields(RowDiff $diff, array &$rows, string $view, ?string $layer, string $field, mixed $value): void
    {
        foreach (self::values($field, $value) as $path => $scalar) {
            $diff->appending(\count($rows));
            $rows[] = ['view' => $view, 'layer' => $layer, 'field' => $path, 'value' => $scalar];
        }
    }

    /** @return iterable<string,string|int|bool|null> */
    public static function values(string $field, mixed $value): iterable
    {
        if (\is_array($value)) {
            // An empty exposure list closes a layer; null permits all its members.
            if ($value === []) {
                yield $field . '.count' => 0;
            }
            foreach ($value as $key => $child) {
                $suffix = \is_int($key) ? "[$key]" : '.' . $key;
                yield from self::values($field . $suffix, $child);
            }

            return;
        }
        if (!\is_string($value) && !\is_bool($value) && $value !== null) {
            throw new UnexpectedValueException('Unexpected view policy field.');
        }
        yield $field => $value;
    }
}
