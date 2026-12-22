<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Core\Ast\ResolvedName;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

/** Projects one resolved installed class-like declaration onto external-supertype facts. */
final class DeclaredClassLikeFactExtractor
{
    public function facts(Stmt\ClassLike $declaration, ?InstallBudget $budget = null): ExternalSupertypes
    {
        $spelling = $declaration->namespacedName?->toString()
            ?? throw new LogicException('A named declaration must carry its resolved name');
        $parent = null;
        if ($declaration instanceof Stmt\Class_ && $declaration->extends !== null) {
            $budget?->require(1, \strlen($declaration->extends->name));
            $parent = ResolvedName::className($declaration->extends);
        }
        $budget?->require((int) ($parent !== null), \strlen($spelling) + \strlen((string) $parent));
        $interfaces = self::interfaces($declaration, $budget);
        [$traits, $aliasesToString] = self::traitFacts($declaration, $budget);

        return new ExternalSupertypes(
            true,
            $spelling,
            self::classType($declaration),
            $parent,
            $interfaces,
            $traits,
            self::declaresToString($declaration),
            $aliasesToString,
            null,
        );
    }

    /** @return list<string> */
    private static function interfaces(Stmt\ClassLike $declaration, ?InstallBudget $budget): array
    {
        $names = match (true) {
            $declaration instanceof Stmt\Class_, $declaration instanceof Stmt\Enum_ => $declaration->implements,
            $declaration instanceof Stmt\Interface_ => $declaration->extends,
            default => [],
        };
        $interfaces = [];
        self::collect($interfaces, $names, $budget);
        if ($declaration instanceof Stmt\Enum_) {
            $budget?->require(1, \strlen('UnitEnum'));
            $interfaces['UnitEnum'] = true;
            if ($declaration->scalarType !== null) {
                $budget?->require(1, \strlen('BackedEnum'));
                $interfaces['BackedEnum'] = true;
            }
        }
        $budget?->require(\count($interfaces), 0);

        return array_keys($interfaces);
    }

    /** @return array{list<string>, bool} */
    private static function traitFacts(Stmt\ClassLike $declaration, ?InstallBudget $budget): array
    {
        $traits = [];
        $aliasesToString = false;
        foreach ($declaration->stmts as $statement) {
            if (!$statement instanceof Stmt\TraitUse) {
                continue;
            }
            self::collect($traits, $statement->traits, $budget);
            foreach ($statement->adaptations as $adaptation) {
                if ($adaptation instanceof Stmt\TraitUseAdaptation\Alias
                    && $adaptation->newName !== null
                    && strcasecmp($adaptation->newName->toString(), '__toString') === 0
                ) {
                    $aliasesToString = true;
                }
            }
        }

        $budget?->require(\count($traits), 0);

        return [array_keys($traits), $aliasesToString];
    }

    private static function declaresToString(Stmt\ClassLike $declaration): bool
    {
        foreach ($declaration->stmts as $method) {
            if ($method instanceof Stmt\ClassMethod && strcasecmp($method->name->toString(), '__toString') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Charge every occurrence before it can collapse into an existing key.
     *
     * @param array<string, true> $resolved
     * @param array<int, Node\Name> $names
     */
    private static function collect(array &$resolved, array $names, ?InstallBudget $budget): void
    {
        $budget?->require(\count($names), 0);
        foreach ($names as $name) {
            // The special-name check lowercases the original alias before consulting the resolved name.
            $budget?->require(1, \strlen($name->name));
            $fqcn = ResolvedName::className($name);
            if ($fqcn === null) {
                throw new LogicException('A class-name position did not resolve to a class');
            }
            $budget?->require(0, \strlen($fqcn));
            $resolved[$fqcn] = true;
        }
    }

    private static function classType(Stmt\ClassLike $declaration): ClassType
    {
        return match (true) {
            $declaration instanceof Stmt\Class_ => ClassType::Class_,
            $declaration instanceof Stmt\Interface_ => ClassType::Interface_,
            $declaration instanceof Stmt\Trait_ => ClassType::Trait_,
            $declaration instanceof Stmt\Enum_ => ClassType::Enum_,
            default => throw new LogicException('Unsupported class-like declaration'),
        };
    }
}
