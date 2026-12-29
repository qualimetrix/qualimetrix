<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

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
        // Each spelling question can add a distinct key to the closed source's used-answer index.
        $this->growth?->index($this->position);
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
}
