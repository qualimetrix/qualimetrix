<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion;

use LogicException;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitMethodSource;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitUseFacts;

/** Encodes declared members, trait composition inputs, deferred-access and method-reference rows for a class or trait. */
final class CohesionMemberWire
{
    public const string DEFERRED_CALL = 'deferredCall';

    public const string DEFERRED_PROPERTY = 'deferredProperty';

    public const string REFERENCE = 'reference';

    /** @return list<array<string, scalar>> */
    public static function declarationRows(CohesionDeclarationData $data, string $key, string $kind): array
    {
        $uses = $data->traitUses();
        $members = $kind === 'trait' || $uses !== []
            ? self::compositionRows($data->methods(), $uses)
            : [];

        return [
            ['tag' => 'declaration', 'key' => $key, 'kind' => $kind, 'rowCount' => 1 + \count($members)],
            ...$members,
        ];
    }

    /** @param list<array<string, scalar>> $rows */
    public static function compositionMembers(string $name, array $rows): CohesionDeclarationData
    {
        $data = new CohesionDeclarationData($name);
        $traitRows = [];
        foreach ($rows as $row) {
            if (($row['tag'] ?? null) === 'declaredMethod') {
                self::addDeclaredMethod($data, $row);
            } else {
                self::checkTraitRow($row);
                $traitRows[] = $row;
            }
        }
        foreach (CohesionTraitUses::fromRows($traitRows) as $use) {
            if ($use->traits === []) {
                throw new LogicException('Cohesion adaptation without a trait use');
            }
            $data->addTraitUse($use);
        }

        return $data;
    }

    /** @param array<string, scalar> $row */
    private static function checkTraitRow(array $row): void
    {
        $fields = match ($row['tag'] ?? null) {
            'trait' => ['name' => false],
            'alias' => ['trait' => true, 'method' => false, 'alias' => true, 'visibility' => true],
            'precedence' => ['trait' => false, 'method' => false, 'excluded' => false],
            default => throw new LogicException('Unknown Cohesion composition fact row'),
        };
        self::checkFields($row, $fields);
    }

    /**
     * @param array<string, scalar> $row
     * @param array<string, bool> $fields
     */
    private static function checkFields(array $row, array $fields): void
    {
        foreach ($fields as $field => $allowsEmpty) {
            if (!\is_string($row[$field] ?? null) || (!$allowsEmpty && $row[$field] === '')) {
                throw new LogicException('Invalid Cohesion trait fact field: ' . $field);
            }
        }
    }

    /**
     * @param array<string, TraitMethodSource> $declaredMethods
     * @param list<TraitUseFacts> $traitUses
     *
     * @return list<array<string, scalar>>
     */
    public static function rows(array $declaredMethods, array $traitUses, int $instancePropertyCount): array
    {
        $rows = self::compositionRows($declaredMethods, $traitUses);
        $rows[] = ['tag' => 'instancePropertyCount', 'count' => $instancePropertyCount];

        return $rows;
    }

    /**
     * @param array<string, TraitMethodSource> $declaredMethods
     * @param list<TraitUseFacts> $traitUses
     *
     * @return list<array<string, scalar>>
     */
    private static function compositionRows(array $declaredMethods, array $traitUses): array
    {
        $rows = [];
        foreach ($declaredMethods as $source) {
            $rows[] = ['tag' => 'declaredMethod', 'name' => $source->originalMethod, 'visibility' => $source->visibility, 'abstract' => $source->isAbstract];
        }
        foreach (CohesionTraitUses::rows($traitUses) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, scalar> $row */
    public static function addRow(LcomClassData $data, array $row): void
    {
        switch ($row['tag'] ?? null) {
            case 'declaredMethod':
                self::addDeclaredMethod($data->declaration(), $row);
                break;
            case 'instancePropertyCount':
                self::addInstancePropertyCount($data, $row);
                break;
            case self::DEFERRED_CALL:
                $data->addDeferredMethodCall((string) $row['caller'], (string) $row['callee']);
                break;
            case self::REFERENCE:
                $data->addMethodReference((string) $row['caller'], (string) $row['callee']);
                break;
            case self::DEFERRED_PROPERTY:
                $data->addDeferredPropertyAccess((string) $row['method'], (string) $row['name']);
                break;
            default:
                throw new LogicException('Unknown LCOM fact row');
        }
    }

    /** @param array<string, scalar> $row */
    private static function addDeclaredMethod(CohesionDeclarationData $data, array $row): void
    {
        $abstract = $row['abstract'] ?? null;
        if (!\is_bool($abstract)) {
            throw new LogicException('LCOM declared method fact must contain a boolean abstract flag');
        }
        $name = $row['name'] ?? null;
        if (!\is_string($name) || $name === '') {
            throw new LogicException('Invalid Cohesion method name');
        }
        $data->declareMethod($name, self::visibility($row['visibility'] ?? null), $abstract);
    }

    /** @param array<string, scalar> $row */
    private static function addInstancePropertyCount(LcomClassData $data, array $row): void
    {
        $count = $row['count'] ?? null;
        if (!\is_int($count) || $count < 0) {
            throw new LogicException('LCOM instance property count fact must be a non-negative integer');
        }
        $data->declaration()->incrementInstancePropertyCount($count);
    }

    /** @return 'public'|'protected'|'private' */
    private static function visibility(mixed $value): string
    {
        return match ($value) {
            'public' => 'public',
            'protected' => 'protected',
            'private' => 'private',
            default => throw new LogicException('Invalid Cohesion method visibility'),
        };
    }
}
