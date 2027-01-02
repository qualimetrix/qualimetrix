<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use UnexpectedValueException;

/** One canonicalization pass. Only admitted answers may reach the canonicalizer. */
final class SpellingReplay implements ExternalClassSpellingInterface
{
    private int $position = 0;
    private bool $consistent = true;

    /** @param list<array{string, ?string}> $lookups */
    public function __construct(
        private readonly array $lookups,
        private readonly ?ExternalClassSpellingInterface $closed = null,
        private readonly ?GraphGrowth $growth = null,
    ) {}

    /** @return array<string, 'declared'|'external'|'unresolved'> */
    public function statuses(GraphInputEvidence $facts): array
    {
        $statuses = [];
        foreach ($facts->canonicalByFold as $fold => $name) {
            $this->growth?->index(\count($statuses));
            $statuses[$fold] = PhpBuiltinClassRegistry::isBuiltin($name) ? 'external' : 'unresolved';
        }
        foreach ($this->lookups as [$name, $answer]) {
            $this->growth?->check();
            if ($answer !== null) {
                $statuses[ClassNameSpelling::fold($name)] = 'external';
            }
        }
        foreach ($facts->declarations as $fact) {
            $this->growth?->check();
            $statuses[ClassNameSpelling::fold($fact->logical->symbolPath->toString())] = 'declared';
        }

        return $statuses;
    }

    public function declaredSpelling(string $className): ?string
    {
        $row = $this->lookups[$this->position] ?? null;
        if (!$this->consistent || $row === null || $row[0] !== $className
            || ($this->closed !== null && $this->closed->declaredSpelling($className) !== $row[1])
        ) {
            $this->consistent = false;

            return null;
        }
        ++$this->position;

        return $row[1];
    }

    public function exhausted(): bool
    {
        return $this->consistent && $this->position === \count($this->lookups);
    }

    /**
     * The canonicalizer emits all declared groups before resolving external spellings.
     * Only full replay can check the individual installed answers.
     *
     * @param array<string,string> $names
     * @param array<string,string> $statuses
     */
    public static function checkCatalog(array $names, array $statuses, int $declarations, int $lookups): void
    {
        $declared = $position = 0;
        foreach ($names as $fold => $name) {
            GraphRecord::endpoint($name);
            $status = $statuses[$fold];
            if (ClassNameSpelling::fold($name) !== $fold || !self::validStatus($name, $status)) {
                throw new UnexpectedValueException('Invalid graph node spelling or status.');
            }
            ++$position;
            if ($status === 'declared' && ++$declared !== $position) {
                throw new UnexpectedValueException('Misplaced declared graph node.');
            }
        }
        if ($declared === 0 || $declared > $declarations || !self::validLookupCount($position - $declared, $lookups)) {
            throw new UnexpectedValueException('Graph nodes contradict graph counts.');
        }
    }

    private static function validLookupCount(int $externalGroups, int $lookups): bool
    {
        // Every external spelling group needs at least one lookup, declared groups need none.
        return $externalGroups === 0 ? $lookups === 0 : $lookups >= $externalGroups;
    }

    private static function validStatus(string $name, string $status): bool
    {
        return match ($status) {
            'declared', 'external' => true,
            'unresolved' => !PhpBuiltinClassRegistry::isBuiltin($name),
            default => false,
        };
    }

    /** @param array<string,string> $names */
    public static function endpoint(array $names, string $spelling): string
    {
        return $names[ClassNameSpelling::fold($spelling)] ?? throw new UnexpectedValueException('Unknown graph endpoint.');
    }
}
