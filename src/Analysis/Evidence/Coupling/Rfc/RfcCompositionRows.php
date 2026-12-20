<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Symbol\MetricSubject;

/** The compact wire admits direct methods only after checking their exact owner. */
final class RfcCompositionRows
{
    private const array VISIBILITY = ['public', 'protected', 'private'];

    public static function decode(ClassLikeDeclaration $fact, MetricRepositoryInterface $repository): RfcDeclarationFacts
    {
        $subject = MetricSubject::declaration($fact->declaration);
        $rows = $repository->getSubject($subject)->entries(RfcCollector::FACTS);
        $key = $fact->declaration->toCanonical();
        $kind = 'Stmt_' . ucfirst($fact->type->value);
        $expected = ['tag' => 'composition', 'key' => $key, 'kind' => $kind, 'rowCount' => \count($rows) - 1];
        if (($rows[0] ?? null) !== $expected) {
            throw new LogicException("Missing or inconsistent RFC composition header for {$key}");
        }

        $members = [];
        $group = -1;
        foreach ($rows as $offset => $row) {
            if ($offset === 0) {
                continue;
            }
            if (($row['tag'] ?? null) === 'method') {
                if ($kind !== 'Stmt_Trait' && $group < 0) {
                    throw new LogicException("Unexpected RFC method for {$key}");
                }
                $members[self::member($row)] = true;
            } else {
                $group = self::useGroup($row, $group);
            }
        }

        return new RfcDeclarationFacts($fact->declaration, $rows, $members);
    }

    /** @param array<string, scalar> $row */
    private static function member(array $row): string
    {
        $member = $row['member'] ?? null;
        if (!\is_string($member) || $member === '' || $member !== strtolower($member)) {
            throw new LogicException('Invalid RFC composition method name');
        }
        self::validateMethodHeader($row);

        return $member;
    }

    /** @param array<string, scalar> $row */
    private static function validateMethodHeader(array $row): void
    {
        if (($row['hook'] ?? null) !== false || !\is_bool($row['abstract'] ?? null)
            || !\in_array($row['visibility'] ?? null, self::VISIBILITY, true) || \count($row) !== 5) {
            throw new LogicException('Invalid RFC composition method');
        }
    }

    /** @param array<string, scalar> $row */
    private static function useGroup(array $row, int $current): int
    {
        $group = $row['group'] ?? null;
        if (!\is_int($group) || $group < max(0, $current)) {
            throw new LogicException('Invalid RFC trait use group');
        }
        $valid = match ($row['tag'] ?? null) {
            'trait' => self::names($row, ['trait']),
            'adaptation' => $group === $current && self::adaptation($row),
            default => false,
        };
        if (!$valid) {
            throw new LogicException('Invalid RFC composition row');
        }

        return $group;
    }

    /** @param array<string, scalar> $row */
    private static function adaptation(array $row): bool
    {
        if (\array_key_exists('insteadOf', $row)) {
            return self::names($row, ['trait', 'method', 'insteadOf']);
        }
        if (!\in_array($row['visibility'] ?? null, ['', ...self::VISIBILITY], true)) {
            return false;
        }
        unset($row['visibility']);

        return self::names($row, ['method'], ['trait', 'alias']);
    }

    /**
     * @param array<string, scalar> $row
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function names(array $row, array $required, array $optional = []): bool
    {
        unset($row['tag'], $row['group']);
        if (array_diff($required, array_keys($row)) !== [] || array_diff(array_keys($row), $required, $optional) !== []) {
            return false;
        }
        foreach ($row as $name) {
            if (!\is_string($name) || $name === '') {
                return false;
            }
        }

        return true;
    }
}
