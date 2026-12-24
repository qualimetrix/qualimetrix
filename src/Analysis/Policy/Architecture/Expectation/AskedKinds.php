<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;

/** Reads `kind` in the vocabulary of `relations`. */
final class AskedKinds
{
    private function __construct() {}

    /** @return non-empty-list<DependencyType> */
    public static function read(mixed $written, EntrySpot $spot): array
    {
        $kinds = [];
        foreach ((array) $written as $token) {
            foreach (self::expand($token, $spot) as $kind) {
                $kinds[$kind->value] = $kind;
            }
        }

        return $kinds === []
            ? throw $spot->refusal('kind', 'the list is empty. Leave "kind" out to judge every kind.')
            : array_values($kinds);
    }

    /** @return non-empty-list<DependencyType> */
    private static function expand(mixed $token, EntrySpot $spot): array
    {
        return (\is_string($token) ? DependencyRelationTokens::expand($token) : null) ?? throw $spot->refusal('kind', \sprintf(
            'unknown dependency kind %s. Accepted: %s.',
            \is_string($token) ? '"' . $token . '"' : get_debug_type($token),
            implode(', ', DependencyRelationTokens::acceptedTokens()),
        ));
    }
}
