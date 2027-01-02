<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use UnexpectedValueException;

final class OccurrenceRecord
{
    /** @return list<mixed> */
    public static function encode(Dependency $edge, int $source): array
    {
        return [
            'edge', $source, $edge->targetLogical()->toString(), $edge->type->value, $edge->location->line(),
            $edge->shape?->value, $edge->attributeSite?->value, $edge->describesNestedAnonymousClass, $edge->interfaceExtends,
            $edge->isSignature(),
        ];
    }

    /** @param array<int,ClassLikeDeclaration> $declarations */
    public static function read(GraphRecordStream $stream, array $declarations): Dependency
    {
        $row = $stream->take('edge', 10, 100);
        $index = $row->number(1);
        $fact = $declarations[$index] ?? throw new UnexpectedValueException('Unknown graph source.');
        $edge = self::restore($row, $fact);
        // A factory must not silently drop a foreign shape, site or declaration flag.
        if (self::encode($edge, $index) !== $row->fields) {
            throw new UnexpectedValueException('Inconsistent occurrence facts.');
        }

        return $edge;
    }

    private static function restore(GraphRecord $row, ClassLikeDeclaration $fact): Dependency
    {
        $source = $fact->declaration;
        $site = $row->location(4, $source->file);
        $type = $row->choice(3, DependencyType::class);
        $target = $row->logical(2);

        return match ($type) {
            DependencyType::Attribute => Dependency::ofAttribute($source, $target, $site, $row->attributeSite(6), $row->flag(7)),
            DependencyType::TypeHint, DependencyType::PropertyType, DependencyType::ConstantType => Dependency::ofType(
                $source,
                $target,
                $type,
                $site,
                $row->shape(5),
                isSignature: $row->flag(9),
            ),
            DependencyType::Extends, DependencyType::Implements, DependencyType::TraitUse => Dependency::ofClassLike(
                $source,
                $target,
                $type,
                $site,
                $row->flag(7),
                !$row->flag(7) && DeclarationRecord::interfaceParent($type, $fact->type),
            ),
            default => Dependency::ofKind($source, $target, $type, $site),
        };
    }
}
