<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use PhpParser\Node;
use Qualimetrix\Core\Ast\ResolvedTraitUse;

/**
 * Both RFC projections preserve the order and spelling of trait adaptations.
 *
 * @phpstan-import-type Adaptation from ResolvedTraitUse
 */
final class RfcTraitUseRows
{
    /** @param list<array<string, scalar>> $rows */
    public static function append(array &$rows, Node\Stmt\TraitUse $use): void
    {
        $group = $use->getStartFilePos();
        foreach (ResolvedTraitUse::traits($use) as $trait) {
            $rows[] = ['tag' => 'trait', 'group' => $group, 'trait' => $trait];
        }
        foreach (ResolvedTraitUse::adaptations($use) as $adaptation) {
            foreach (self::adaptationRows($adaptation, $group) as $row) {
                $rows[] = $row;
            }
        }
    }

    /**
     * @param Adaptation $adaptation
     *
     * @return iterable<array<string, scalar>>
     */
    private static function adaptationRows(array $adaptation, int $group): iterable
    {
        $row = ['tag' => 'adaptation', 'group' => $group, 'method' => $adaptation['method']];
        if ($adaptation['trait'] !== null) {
            $row['trait'] = $adaptation['trait'];
        }
        if (isset($adaptation['insteadOf'])) {
            foreach ($adaptation['insteadOf'] as $excluded) {
                yield [...$row, 'insteadOf' => $excluded];
            }

            return;
        }
        if ($adaptation['alias'] !== null) {
            $row['alias'] = $adaptation['alias'];
        }
        $row['visibility'] = $adaptation['visibility'] ?? '';
        yield $row;
    }
}
