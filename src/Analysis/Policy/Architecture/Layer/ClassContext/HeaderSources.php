<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Live placement alone re-derives implicit methods while preserving ordinary PHP fallback choices.
 *
 * @phpstan-import-type Projection from DeclarationRelations
 */
final class HeaderSources
{
    /** @var array<string, list<string>> */
    private array $direct = [];
    /** @var array<string, bool> */
    private array $extended = [];

    /** @param Projection|null $projection */
    public function __construct(
        private readonly NameSpellingIndex $spellings,
        private readonly ?array $projection,
    ) {}

    public function spellingOf(string $name): string
    {
        return PhpBuiltinClassRegistry::canonicalName($name) ?? $this->spellings->spellingOf($name) ?? $name;
    }

    public function disputed(string $name): bool
    {
        return $this->projection !== null && $this->projection['conflicts'] !== []
            && isset($this->projection['conflicts'][($this->projection['fold'])($name)]);
    }

    public function project(string $name): bool
    {
        return $this->projection !== null && isset($this->projection['project'][($this->projection['fold'])($name)]);
    }

    /** Freeze which lists were empty before adding the projected Stringable edge. */
    public function rememberFallback(string $name, ?string $implicit, DeclarationRelationIndex $relations): void
    {
        if (!isset($this->projection['builtins'][$name])) {
            return;
        }
        $php = PhpBuiltinClassHierarchy::interfacesOf($name) ?? [];
        $synthetic = $name === 'Stringable' || \in_array('Stringable', $php, true);
        $this->direct[$name] = $relations->implementsOf($name) !== [] || ($synthetic && $implicit === 'implements')
            ? [] : array_values(array_diff($php, ['Stringable']));
        if ($implicit === 'extends' && $relations->extendsOf($name) === null) {
            $this->extended[$name] = !$synthetic;
        }
    }

    /**
     * A cut header leaves the walk open. Explicit parents win in the caller.
     *
     * @param callable(string): (list<string>|null) $builtin
     *
     * @return list<string>|null
     */
    public function fallback(string $name, callable $builtin): ?array
    {
        return $this->disputed($name) ? null : $builtin($name);
    }

    /**
     * @param list<string>|null $declared
     * @param list<string>|null $php
     *
     * @return list<string>|null
     */
    public function above(string $name, ?array $declared, ?array $php): ?array
    {
        if (!isset($this->extended[$name])) {
            return $declared ?? $php;
        }

        return $this->extended[$name] ? [...($php ?? []), ...($declared ?? [])] : $declared ?? [];
    }

    /**
     * @param list<string> $declared
     *
     * @return list<string>
     */
    public function directInterfaces(string $name, array $declared): array
    {
        if (isset($this->direct[$name])) {
            return $this->direct[$name] === [] ? $declared : [...$this->direct[$name], ...$declared];
        }

        return $declared !== [] ? $declared : $this->builtinInterfaces($name) ?? [];
    }

    public function builtinStringability(string $name): ?bool
    {
        if ($name === 'Stringable') {
            return $this->disputed($name) ? null : true;
        }
        $interfaces = $this->builtinInterfaces($name);

        return $interfaces === null ? null : \in_array('Stringable', $interfaces, true);
    }

    /** @return list<string>|null */
    private function builtinInterfaces(string $name): ?array
    {
        return isset($this->projection['builtins'][$name]) ? null : PhpBuiltinClassHierarchy::interfacesOf($name);
    }

    /** @return list<string> */
    public function attributes(string $name): array
    {
        return $this->disputed($name) ? [] : PhpBuiltinClassHierarchy::attributesOf($name) ?? [];
    }

    /** A previously visited external endpoint may have exposed a trait alias before this class was observed. */
    public function stringabilityKnown(string $key): bool
    {
        return !isset($this->projection['observed'][0][$key]) || $this->projection['observed'][0][$key]->implicitStringableKnown;
    }

    public function installedTarget(string $name): string
    {
        return $this->projection['targets'][$name] ?? $name;
    }

    /** A spelling seen only in a dependency is not a project declaration. */
    public static function installedSpelling(string $name, ?SymbolPath $project): string
    {
        return PhpBuiltinClassRegistry::canonicalName($name) ?? $project?->toString() ?? $name;
    }
}
