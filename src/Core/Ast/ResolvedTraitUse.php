<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence;

/**
 * Reads one use statement in source order, preserving method spelling and grouped exclusions.
 *
 * @phpstan-type Adaptation array{trait: ?string, method: string, alias: ?string, visibility: 'public'|'protected'|'private'|null}
 *     |array{trait: ?string, method: string, insteadOf: list<string>}
 */
final class ResolvedTraitUse
{
    /** @return list<string> */
    public static function traits(TraitUse $use): array
    {
        return array_map(self::name(...), array_values($use->traits));
    }

    /** @return iterable<Adaptation> */
    public static function adaptations(TraitUse $use): iterable
    {
        foreach ($use->adaptations as $adaptation) {
            $trait = $adaptation->trait === null ? null : self::name($adaptation->trait);
            $method = $adaptation->method->toString();
            if ($adaptation instanceof Alias) {
                yield [
                    'trait' => $trait,
                    'method' => $method,
                    'alias' => $adaptation->newName?->toString(),
                    'visibility' => match ($adaptation->newModifier) {
                        Class_::MODIFIER_PUBLIC => 'public',
                        Class_::MODIFIER_PROTECTED => 'protected',
                        Class_::MODIFIER_PRIVATE => 'private',
                        default => null,
                    },
                ];
            } elseif ($adaptation instanceof Precedence) {
                yield ['trait' => $trait, 'method' => $method, 'insteadOf' => array_map(self::name(...), array_values($adaptation->insteadof))];
            }
        }
    }

    private static function name(Name $trait): string
    {
        return ResolvedName::className($trait) ?? $trait->toString();
    }
}
