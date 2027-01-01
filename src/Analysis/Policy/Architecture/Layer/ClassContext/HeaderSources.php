<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Only the conflict binding shadows PHP headers with project declarations and freezes installation reads. */
final readonly class HeaderSources
{
    /**
     * @param array<string, SymbolPath> $project
     * @param array<string, true> $conflicts
     * @param array<string, ClassContext> $contexts
     * @param (Closure(string): string)|null $fold
     */
    public function __construct(
        private NameSpellingIndex $spellings,
        private array $project = [],
        private array $conflicts = [],
        private array $contexts = [],
        private ?Closure $fold = null,
    ) {}

    public function spellingOf(string $name): string
    {
        return PhpBuiltinClassRegistry::canonicalName($name) ?? $this->spellings->spellingOf($name) ?? $name;
    }

    public function disputed(string $name): bool
    {
        return $this->fold !== null && isset($this->conflicts[($this->fold)($name)]);
    }

    public function project(string $name): bool
    {
        return $this->fold !== null && isset($this->project[($this->fold)($name)]);
    }

    /**
     * A complete project header adds no fallback edges. A cut header leaves the walk open.
     *
     * @param callable(string): (list<string>|null) $builtin
     *
     * @return list<string>|null
     */
    public function fallback(string $name, callable $builtin): ?array
    {
        if ($this->project($name)) {
            return $this->disputed($name) ? null : [];
        }

        return $builtin($name);
    }

    /** @return list<string>|null */
    public function builtinInterfaces(string $name): ?array
    {
        return $this->project($name) ? null : PhpBuiltinClassHierarchy::interfacesOf($name);
    }

    /** @return list<string> */
    public function attributes(string $name): array
    {
        return $this->project($name) ? [] : PhpBuiltinClassHierarchy::attributesOf($name) ?? [];
    }

    /** A previously visited external endpoint may have exposed a trait alias before this class was observed. */
    public function stringabilityKnown(string $key): bool
    {
        return !isset($this->contexts[$key]) || $this->contexts[$key]->implicitStringableKnown;
    }

    public function installedTarget(string $name): string
    {
        return $this->project($name) ? $this->spellingOf($name) : $name;
    }
}
