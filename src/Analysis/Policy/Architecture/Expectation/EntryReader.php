<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;

/** Reads the written form of one entry; what the names mean is judged after substitution. */
final readonly class EntryReader
{
    private const array KEYS = ['edge', 'class', 'expect', 'kind', 'signature', 'given', 'with'];

    public function __construct(private ExpectedAnswers $answers) {}

    public function read(mixed $written, EntrySpot $spot): AuthoredExpectation
    {
        $entry = self::map($written, $spot);
        $classes = isset($entry['edge']) ? self::route($entry['edge'], $spot) : [$spot->text($entry['class'], 'class')];
        $kinds = \array_key_exists('kind', $entry) ? self::kinds($entry['kind'], $spot) : DependencyType::cases();
        if (isset($entry['class'])) {
            $kinds = !\array_key_exists('kind', $entry) ? [] : throw $spot->refusal('kind', 'only an "edge" has a kind.');
        }
        $expected = $this->answers->read($entry['expect'] ?? null, AnswerVocabulary::forClasses(\count($classes)), $spot);
        $given = \array_key_exists('given', $entry) ? StatedFacts::read($entry['given'], $spot) : [];
        $rows = \array_key_exists('with', $entry) ? Placeholders::rows($entry['with'], $spot) : [[]];
        Placeholders::judge([...$classes, ...array_values((array) $expected), ...StatedFacts::texts($given)], $rows, $spot);

        return new AuthoredExpectation($spot, $classes, $kinds, $expected, $given, $rows, self::signature($entry, \count($classes), $spot));
    }

    /** @param array<array-key, mixed> $entry */
    private static function signature(array $entry, int $classes, EntrySpot $spot): ?bool
    {
        if (!\array_key_exists('signature', $entry)) {
            return null;
        }
        if (!\is_bool($entry['signature'])) {
            throw $spot->refusal('signature', 'write true or false.');
        }
        $native = array_column(CaseLinks::NATIVE_TYPES, 'value');
        $kinds = (array) ($entry['kind'] ?? []);
        if ($classes !== 2 || $kinds === [] || !array_is_list($kinds) || array_diff($kinds, $native) !== []) {
            throw $spot->refusal('signature', 'use an edge between two classes and name only native kinds: ' . implode(', ', $native) . '.');
        }

        return $entry['signature'];
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $entry, EntrySpot $spot): array
    {
        if (!\is_array($entry) || array_is_list($entry)) {
            throw $spot->refusal(null, 'an entry is a map with "edge" or "class" and "expect".');
        }
        $unknown = array_diff(array_map(strval(...), array_keys($entry)), self::KEYS);
        if ($unknown !== []) {
            throw $spot->refusal(null, \sprintf('unknown key "%s". Accepted keys: %s.', implode('", "', $unknown), implode(', ', self::KEYS)));
        }
        if (isset($entry['edge']) === isset($entry['class'])) {
            throw $spot->refusal(null, 'write either "edge" or "class".');
        }

        return $entry;
    }

    /** @return non-empty-list<string> */
    private static function route(mixed $written, EntrySpot $spot): array
    {
        $classes = array_map(trim(...), explode('->', $spot->text($written, 'edge')));
        if (\count($classes) < 2 || \in_array('', $classes, true)) {
            throw $spot->refusal('edge', "write 'App\\A -> App\\B', or a longer route through the classes in between.");
        }

        return $classes;
    }

    /**
     * Reads `kind` in the vocabulary of `relations`.
     *
     * @return non-empty-list<DependencyType>
     */
    private static function kinds(mixed $written, EntrySpot $spot): array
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
