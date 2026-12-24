<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

/**
 * What one file knows about a class or a trait, as the rows that cross to the run-wide phase.
 *
 * A class carries the private members its own file leaves unused, a trait the members its code
 * uses. Both name the traits declared elsewhere.
 */
final readonly class UnusedPrivateFacts
{
    public const string KEY = 'code-smell.unused-private-facts';

    public const string METHOD = 'method';
    public const string PROPERTY = 'property';
    public const string CONSTANT = 'constant';

    private const string TRAIT_CODE = 'trait-code';
    private const string CLASS_CODE = 'class-code';

    /**
     * @param list<array{kind: string, name: string, line: int}> $unused
     * @param array<string, true> $used kind and name of a used member => true
     * @param array<string, true> $open kinds a magic method makes reachable by any name
     * @param list<string> $traits names of the used traits other files declare
     */
    private function __construct(
        public bool $isTrait,
        public array $unused,
        public array $used,
        public array $open,
        public array $traits,
    ) {}

    /** @return non-empty-list<array<string, scalar>> */
    public static function rows(UnusedPrivateClassData $data): array
    {
        $rows = [['tag' => $data->isTrait ? self::TRAIT_CODE : self::CLASS_CODE]];
        foreach (array_keys($data->traitsElsewhere) as $trait) {
            $rows[] = ['tag' => 'trait', 'name' => (string) $trait];
        }

        return [...$rows, ...$data->isTrait ? self::usedRows($data) : self::unusedRows($data)];
    }

    /** @param list<array<string, scalar>> $rows */
    public static function fromRows(array $rows): self
    {
        $unused = $used = $open = $traits = [];
        $isTrait = false;
        foreach ($rows as $row) {
            $kind = (string) ($row['kind'] ?? '');
            $name = (string) ($row['name'] ?? '');
            match ($row['tag']) {
                self::TRAIT_CODE => $isTrait = true,
                'trait' => $traits[] = $name,
                'unused' => $unused[] = ['kind' => $kind, 'name' => $name, 'line' => (int) $row['line']],
                'used' => $used[self::member($kind, $name)] = true,
                'open' => $open[$kind] = true,
                default => null,
            };
        }

        return new self($isTrait, $unused, $used, $open, $traits);
    }

    /** Whether the code of this trait may use the member. */
    public function uses(string $kind, string $name): bool
    {
        return isset($this->open[$kind]) || isset($this->used[self::member($kind, $name)]);
    }

    /** Method names are case-insensitive, property and constant names are not. */
    private static function member(string $kind, string $name): string
    {
        return $kind . ':' . ($kind === self::METHOD ? strtolower($name) : $name);
    }

    /** @return list<array<string, scalar>> */
    private static function unusedRows(UnusedPrivateClassData $data): array
    {
        $rows = [];
        foreach ([self::METHOD => $data->getUnusedMethods(), self::PROPERTY => $data->getUnusedProperties(), self::CONSTANT => $data->getUnusedConstants()] as $kind => $members) {
            foreach ($members as $name => $line) {
                $rows[] = ['tag' => 'unused', 'kind' => $kind, 'name' => (string) $name, 'line' => $line];
            }
        }

        return $rows;
    }

    /** @return list<array<string, scalar>> */
    private static function usedRows(UnusedPrivateClassData $data): array
    {
        $rows = [];
        foreach ([self::METHOD => $data->opensMethods, self::PROPERTY => $data->opensProperties] as $kind => $open) {
            if ($open) {
                $rows[] = ['tag' => 'open', 'kind' => $kind];
            }
        }
        foreach ([self::METHOD => $data->usedMethods, self::PROPERTY => $data->usedProperties, self::CONSTANT => $data->usedConstants] as $kind => $members) {
            foreach (array_keys($members) as $name) {
                $rows[] = ['tag' => 'used', 'kind' => $kind, 'name' => (string) $name];
            }
        }

        return $rows;
    }
}
