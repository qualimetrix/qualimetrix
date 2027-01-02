<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use UnexpectedValueException;

final class DeclarationRecord
{
    /** @return list<mixed> */
    public static function encode(ClassLikeDeclaration $fact): array
    {
        $path = $fact->declaration;

        return [
            'declaration', $path->logical->toString(), $path->file->value(), $path->ordinal->value,
            $fact->type->value, $fact->declaresToString, $fact->aliasesTraitMethodAsToString,
        ];
    }

    /** @return list<ClassLikeDeclaration> */
    public static function read(GraphRecordStream $stream, int $count): array
    {
        $facts = $seen = [];
        for ($i = 0; $i < $count; ++$i) {
            $row = $stream->take('declaration', 7, 50);
            $path = DeclarationPath::of($row->symbol(1), self::file($row->text(2)), DeclarationOrdinal::fromWire($row->number(3)));
            $key = $path->toCanonical();
            if (isset($seen[$key])) {
                throw new UnexpectedValueException('Repeated graph declaration.');
            }
            $stream->growth?->index($i);
            $seen[$key] = true;
            $type = $row->choice(4, ClassType::class);
            $stream->growth?->append($i);
            $facts[] = ClassLikeDeclaration::of($path, $type, $row->flag(5), $row->flag(6));
        }

        return $facts;
    }

    public static function interfaceParent(DependencyType $type, ClassType $owner): bool
    {
        if ($type === DependencyType::Extends && !\in_array($owner, [ClassType::Class_, ClassType::Interface_], true)) {
            throw new UnexpectedValueException('Invalid graph parent.');
        }
        if ($type === DependencyType::Implements && !\in_array($owner, [ClassType::Class_, ClassType::Enum_], true)) {
            throw new UnexpectedValueException('Invalid interface implementation.');
        }

        return $type === DependencyType::Extends && $owner === ClassType::Interface_;
    }

    private static function file(string $name): RelativePath
    {
        try {
            $path = RelativePath::fromString($name);
        } catch (InvalidArgumentException $error) {
            throw new UnexpectedValueException('Invalid graph file.', previous: $error);
        }
        if ($path->value() !== $name || str_contains($name, "\0")) {
            throw new UnexpectedValueException('Invalid graph file.');
        }

        return $path;
    }
}
