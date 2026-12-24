<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Declaration relations used to build one run's class contexts. */
final class DeclarationRelations
{
    /** Stands for whatever a class with unstated facts may extend or implement; no such type can be placed. */
    private const string UNSTATED_ANCESTOR = 'Qualimetrix\Unstated\\';

    /** @var array<string, ClassLikeDeclaration|null> Strongest Stringable evidence, null for conflicting declaration kinds. */
    private array $declarations = [];

    private readonly DeclarationRelationIndex $relations;
    public readonly InstalledFacts $installed;

    /**
     * @param Closure(string): ?ExternalSupertypes $lookup
     * @param list<string> $unstated declared classes that exist by name alone. Membership already has a state
     *                               for that: a class it knows from outside the graph has unknown attributes,
     *                               and a supertype it cannot follow leaves the ancestry open.
     */
    public function __construct(
        DependencyFactsInterface $graph,
        private readonly NameSpellingIndex $spellings,
        Closure $lookup,
        private readonly ?AssignmentWork $work = null,
        private readonly array $unstated = [],
    ) {
        $this->relations = new DeclarationRelationIndex($graph, $this->nameOf(...), $work);
        $this->installed = new InstalledFacts($this->relations, $unstated === [] ? $lookup : fn(string $fqn): ?ExternalSupertypes => $this->unstatedFacts($fqn) ?? $lookup($fqn), $work);
        $this->collectDeclarations($graph);
    }

    private function unstatedFacts(string $fqn): ?ExternalSupertypes
    {
        if (\in_array($fqn, $this->unstated, true)) {
            $ancestor = self::UNSTATED_ANCESTOR . $fqn;

            return new ExternalSupertypes(true, $fqn, ClassType::Class_, $ancestor, [$ancestor], [], false, false, null);
        }

        return str_starts_with($fqn, self::UNSTATED_ANCESTOR) ? ExternalSupertypes::notPlaced() : null;
    }

    public function spellingOf(string $fqn): string
    {
        $this->work?->bytes(\strlen($fqn));

        return PhpBuiltinClassRegistry::canonicalName($fqn)
            ?? $this->spellings->spellingOf($fqn)
            ?? $fqn;
    }

    /** @return list<string> */
    public function attributesOf(string $fqn): array
    {
        $attributes = $this->relations->attributesOf($fqn);
        if ($attributes !== null) {
            return $attributes;
        }
        $this->work?->bytes(\strlen($fqn));

        return PhpBuiltinClassHierarchy::attributesOf($fqn) ?? [];
    }

    /** @return list<string> */
    public function memberAttributesOf(string $fqn): array
    {
        return $this->relations->memberAttributesOf($fqn);
    }

    /** @return list<string>|null */
    public function extendsOf(string $fqn): ?array
    {
        return $this->relations->extendsOf($fqn);
    }

    /** @return list<string> */
    public function implementsOf(string $fqn): array
    {
        return $this->relations->implementsOf($fqn);
    }

    /** @return array<string, list<string>> */
    public function implementsMap(): array
    {
        return $this->relations->implementsMap();
    }

    /** @return list<string> */
    public function traitsOf(string $fqn): array
    {
        return $this->relations->traitsOf($fqn);
    }

    /** @return list<string> */
    public function stringableSources(string $fqn, ?AssignmentWork $work): array
    {
        $traits = $this->traitsOf($fqn);
        $parents = $this->extendsOf($fqn) ?? [];
        $interfaces = $this->implementsOf($fqn);
        $work?->reserve(\count($traits) + \count($parents) + \count($interfaces));

        return [...$traits, ...$parents, ...$interfaces];
    }

    public function isInterface(string $fqn): bool
    {
        return $this->relations->isInterface($fqn);
    }

    public function declarationOf(string $fqn): ?ClassLikeDeclaration
    {
        return $this->declarations[$fqn] ?? null;
    }

    public function hasDeclaration(string $fqn): bool
    {
        return \array_key_exists($fqn, $this->declarations);
    }

    /** @return list<string> */
    public function declarationNames(): array
    {
        return array_keys($this->declarations);
    }

    public function addImplicitStringable(string $fqn, ClassType $type): void
    {
        $this->relations->addImplicitStringable($fqn, $type);
    }

    private function collectDeclarations(DependencyFactsInterface $graph): void
    {
        foreach ($graph->getClassLikeDeclarations() as $declaration) {
            $fqn = $this->nameOf($declaration->logical->symbolPath);
            if ($fqn === null || \in_array($fqn, $this->unstated, true)) {
                continue;
            }
            $this->recordBody($fqn, $declaration);
            $this->relations->recordDeclarationKind($fqn, $declaration->type);
        }
    }

    private function recordBody(string $fqn, ClassLikeDeclaration $body): void
    {
        if (!$this->hasDeclaration($fqn)) {
            $this->declarations[$fqn] = $body;
            return;
        }
        $previous = $this->declarations[$fqn];
        if ($previous === null || $previous->type !== $body->type) {
            $this->declarations[$fqn] = null;
            return;
        }
        // A declared method proves the result; an alias alone preserves doubt.
        if (!$previous->declaresToString && ($body->declaresToString || $body->aliasesTraitMethodAsToString)) {
            $this->declarations[$fqn] = $body;
        }
    }

    private function nameOf(SymbolPath $path): ?string
    {
        $fqn = self::fqn($path);

        return $fqn === null ? null : $this->spellingOf($fqn);
    }

    private static function fqn(SymbolPath $path): ?string
    {
        if ($path->type === null || $path->type === '') {
            return null;
        }

        return $path->namespace === null || $path->namespace === ''
            ? $path->type
            : $path->namespace . '\\' . $path->type;
    }
}
