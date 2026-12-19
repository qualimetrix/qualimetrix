<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use PhpParser\Node;
use Qualimetrix\Core\Ast\ResolvedName;

/** Both RFC projections preserve the order and spelling of trait adaptations. */
final class RfcTraitUseRows
{
    /** @param list<array<string, scalar>> $rows */
    public static function append(array &$rows, Node\Stmt\TraitUse $use): void
    {
        $group = $use->getStartFilePos();
        foreach ($use->traits as $trait) {
            $rows[] = ['tag' => 'trait', 'group' => $group, 'trait' => self::name($trait)];
        }
        foreach ($use->adaptations as $adaptation) {
            foreach (self::adaptationRows($adaptation, $group) as $row) {
                $rows[] = $row;
            }
        }
    }

    private static function name(Node\Name $trait): string
    {
        return ResolvedName::className($trait) ?? $trait->toString();
    }

    /** @return iterable<array<string, scalar>> */
    private static function adaptationRows(Node\Stmt\TraitUseAdaptation $adaptation, int $group): iterable
    {
        $row = ['tag' => 'adaptation', 'group' => $group, 'method' => $adaptation->method->toString()];
        if ($adaptation->trait !== null) {
            $row['trait'] = self::name($adaptation->trait);
        }
        if ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Alias) {
            yield self::alias($row, $adaptation);
        } elseif ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Precedence) {
            foreach ($adaptation->insteadof as $excluded) {
                yield [...$row, 'insteadOf' => self::name($excluded)];
            }
        }
    }

    /**
     * @param array<string, scalar> $row
     *
     * @return array<string, scalar>
     */
    private static function alias(array $row, Node\Stmt\TraitUseAdaptation\Alias $adaptation): array
    {
        if ($adaptation->newName !== null) {
            $row['alias'] = $adaptation->newName->toString();
        }
        $row['visibility'] = match ($adaptation->newModifier) {
            Node\Stmt\Class_::MODIFIER_PUBLIC => 'public',
            Node\Stmt\Class_::MODIFIER_PROTECTED => 'protected',
            Node\Stmt\Class_::MODIFIER_PRIVATE => 'private',
            default => '',
        };

        return $row;
    }
}
