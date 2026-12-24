<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

/** The traits this run read, and what they leave unused of the classes that use them. */
final readonly class ReadTraits
{
    /** @param array<string, non-empty-list<UnusedPrivateFacts>> $declarations lowercase trait name => its declarations */
    public function __construct(private array $declarations) {}

    /**
     * The members neither the class nor its traits use; null when a member is left over and a
     * trait was not read.
     *
     * @return list<array{kind: string, name: string, line: int}>|null
     */
    public function leftUnused(UnusedPrivateFacts $class): ?array
    {
        if ($class->unused === []) {
            return [];
        }
        $traits = $this->usedBy($class);

        return $traits === null ? null : array_values(array_filter(
            $class->unused,
            static fn(array $member): bool => !array_any($traits, static fn(UnusedPrivateFacts $trait): bool => $trait->uses($member['kind'], $member['name'])),
        ));
    }

    /**
     * Every declaration of every trait the class uses, directly or through another trait; null when
     * one of them was not read. Declarations sharing a name are all taken: any may be the used one.
     *
     * @return list<UnusedPrivateFacts>|null
     */
    private function usedBy(UnusedPrivateFacts $class): ?array
    {
        $used = $seen = [];
        $pending = $class->traits;
        while ($pending !== []) {
            $name = strtolower(array_pop($pending));
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            if (!isset($this->declarations[$name])) {
                return null;
            }
            foreach ($this->declarations[$name] as $trait) {
                $used[] = $trait;
                array_push($pending, ...$trait->traits);
            }
        }

        return $used;
    }
}
