<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyIdentityCanonicalizer;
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
    ) {}

    /** @return array<string, 'declared'|'external'|'unresolved'>|null */
    public static function verifiedStatuses(GraphInputEvidence $facts, ExternalClassSpellingInterface $closed): ?array
    {
        $replay = new self($facts->lookups, $closed);
        [$canonical] = (new DependencyIdentityCanonicalizer($replay))->spellings($facts->dependencies, $facts->declarations);
        if (!$replay->exhausted() || $canonical !== $facts->canonicalByFold) {
            return null;
        }

        $statuses = [];
        foreach ($canonical as $fold => $name) {
            $statuses[$fold] = PhpBuiltinClassRegistry::isBuiltin($name) ? 'external' : 'unresolved';
        }
        foreach ($facts->lookups as [$name, $answer]) {
            if ($answer !== null) {
                $statuses[ClassNameSpelling::fold($name)] = 'external';
            }
        }
        foreach ($facts->declarations as $fact) {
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
}
