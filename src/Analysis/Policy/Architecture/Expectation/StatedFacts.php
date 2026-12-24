<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

/** Reads `given`: the classes of a case and what their headers say. */
final class StatedFacts
{
    private const array FACTS = ['implements', 'extends', 'attributes', 'member_attributes'];

    private function __construct() {}

    /** @return array<string, array<string, list<string>>> class => fact => types */
    public static function read(mixed $written, EntrySpot $spot): array
    {
        if (!\is_array($written) || $written === [] || array_is_list($written)) {
            throw $spot->refusal('given', "write a map of classes to their facts, as in {'App\\A': {implements: 'App\\B'}}; {} states that a class has none.");
        }
        $given = [];
        foreach ($written as $class => $facts) {
            $given[(string) $class] = self::ofClass($facts, 'given.' . $class, $spot);
        }

        return $given;
    }

    /** @return array<string, list<string>> */
    private static function ofClass(mixed $written, string $key, EntrySpot $spot): array
    {
        if (!\is_array($written) || $written !== [] && array_is_list($written)) {
            throw $spot->refusal($key, 'write a map of facts, or {} when the class has none.');
        }
        $facts = [];
        foreach ($written as $fact => $types) {
            if (!\in_array($fact, self::FACTS, true)) {
                throw $spot->refusal($key, \sprintf('unknown fact "%s". Accepted: %s.', $fact, implode(', ', self::FACTS)));
            }
            if ($types === null || $types === []) {
                throw $spot->refusal($key . '.' . $fact, \sprintf('names no type. Leave "%s" out, or write {} for a class without any facts.', $fact));
            }
            $facts[$fact] = array_map(
                static fn(mixed $type): string => $spot->text($type, $key . '.' . $fact),
                array_values((array) $types),
            );
        }

        return $facts;
    }

    /**
     * @param array<string, array<string, list<string>>> $given
     *
     * @return list<string>
     */
    public static function texts(array $given): array
    {
        return array_merge(array_keys($given), ...array_map(
            static fn(array $facts): array => array_merge(...array_values($facts)),
            array_values($given),
        ));
    }
}
