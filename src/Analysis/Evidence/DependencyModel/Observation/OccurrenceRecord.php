<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\LogicalClassPath;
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
        $line = $row->number(4);
        if ($line === 0) {
            throw new UnexpectedValueException('Invalid occurrence line.');
        }
        $type = $row->choice(3, DependencyType::class);
        $edge = self::restore($row, $fact, $type, new DependencyLocation($fact->declaration->file, $line));
        // A factory must not silently drop a foreign shape, site or declaration flag.
        if (self::encode($edge, $index) !== $row->fields) {
            throw new UnexpectedValueException('Inconsistent occurrence facts.');
        }

        return $edge;
    }

    private static function restore(
        GraphRecord $row,
        ClassLikeDeclaration $fact,
        DependencyType $type,
        DependencyLocation $site,
    ): Dependency {
        $source = $fact->declaration;
        $target = new LogicalClassPath($row->symbol(2));

        return match ($type) {
            DependencyType::Attribute => Dependency::ofAttribute($source, $target, $site, $row->choice(6, AttributeSite::class), $row->flag(7)),
            DependencyType::TypeHint, DependencyType::PropertyType, DependencyType::ConstantType => Dependency::ofType(
                $source,
                $target,
                $type,
                $site,
                $row->choice(5, TypeShape::class),
                isSignature: $row->flag(9),
            ),
            DependencyType::Extends, DependencyType::Implements, DependencyType::TraitUse => Dependency::ofClassLike(
                $source,
                $target,
                $type,
                $site,
                $row->flag(7),
                self::interfaceParent($row, $type, $fact->type),
            ),
            default => Dependency::ofKind($source, $target, $type, $site),
        };
    }

    private static function interfaceParent(GraphRecord $row, DependencyType $type, ClassType $owner): bool
    {
        if ($row->flag(7)) {
            return false;
        }
        if ($type === DependencyType::Extends && !\in_array($owner, [ClassType::Class_, ClassType::Interface_], true)) {
            throw new UnexpectedValueException('Invalid graph parent.');
        }
        if ($type === DependencyType::Implements && !\in_array($owner, [ClassType::Class_, ClassType::Enum_], true)) {
            throw new UnexpectedValueException('Invalid interface implementation.');
        }

        return $type === DependencyType::Extends && $owner === ClassType::Interface_;
    }
}
