<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

/**
 * Private member declarations and member uses of one class, or the member uses of one trait.
 */
final class UnusedPrivateClassData
{
    /** @var array<string, int> name => line */
    public array $declaredMethods = [];

    /** @var array<string, int> name => line */
    public array $declaredProperties = [];

    /** @var array<string, int> name => line */
    public array $declaredConstants = [];

    /** @var array<string, true> lowercase name => true */
    public array $usedMethods = [];

    /** @var array<string, true> */
    public array $usedProperties = [];

    /** @var array<string, true> */
    public array $usedConstants = [];

    /** @var array<string, true> names of the used traits, own or nested, that this file does not declare */
    public array $traitsElsewhere = [];

    /** Whether `__call` or `__callStatic` makes any private method reachable. */
    public bool $opensMethods = false;

    /** Whether `__get` or `__set` makes any private property reachable. */
    public bool $opensProperties = false;

    public function __construct(
        public readonly ?string $namespace,
        public readonly string $className,
        public readonly int $line,
        public readonly int $startFilePos = 0,
        public readonly bool $isTrait = false,
    ) {}

    /** The fully qualified name of the class. */
    public function qualifiedName(): string
    {
        return $this->namespace === null || $this->namespace === '' ? $this->className : $this->namespace . '\\' . $this->className;
    }

    /**
     * Records the dynamic access a declared magic method opens for the whole class, whatever its
     * visibility and letter case, and whether it is declared in the class or in a used trait.
     */
    public function noteMethodDeclaration(string $name): void
    {
        match (strtolower($name)) {
            '__call', '__callstatic' => $this->opensMethods = true,
            '__get', '__set' => $this->opensProperties = true,
            default => null,
        };
    }

    /**
     * Returns unused private methods (name => line).
     *
     * If the class defines __call or __callStatic, all private methods are
     * considered potentially reachable and an empty array is returned.
     *
     * @return array<string, int>
     */
    public function getUnusedMethods(): array
    {
        if ($this->opensMethods) {
            return [];
        }

        return array_filter(
            $this->declaredMethods,
            fn(string $name): bool => !isset($this->usedMethods[strtolower($name)]),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Returns unused private properties (name => line).
     *
     * If the class defines __get or __set, all private properties are
     * considered potentially reachable and an empty array is returned.
     *
     * @return array<string, int>
     */
    public function getUnusedProperties(): array
    {
        if ($this->opensProperties) {
            return [];
        }

        return array_diff_key($this->declaredProperties, $this->usedProperties);
    }

    /**
     * Returns unused private constants (name => line).
     *
     * @return array<string, int>
     */
    public function getUnusedConstants(): array
    {
        return array_diff_key($this->declaredConstants, $this->usedConstants);
    }
}
