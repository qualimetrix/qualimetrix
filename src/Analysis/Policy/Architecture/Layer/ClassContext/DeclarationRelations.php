<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\AnalysedDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\NameSpellingIndex;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Declaration relations used to build one run's class contexts.
 *
 * @phpstan-type Observations array{array<string, ClassContext>, array<string, ExternalSupertypes>}
 * @phpstan-type Projection array{project: array<string, SymbolPath>, conflicts: array<string, true>, targets: array<string, string>, builtins: array<string, true>, observed: Observations, doubts: array<string, int>|null, fold: Closure(string): string}
 */
final class DeclarationRelations
{
    /** @var array<string, ClassLikeDeclaration|null> Strongest Stringable evidence, null for conflicting declaration kinds. */
    private array $declarations = [];

    /** @var array<string, true> */
    private array $unstated = [];

    private readonly DeclarationRelationIndex $relations;
    public readonly InstalledFacts $installed;
    public readonly HeaderSources $headers;

    /**
     * @param Closure(string): ?ExternalSupertypes $lookup
     * @param array<string, true>|null $stated see {@see ClassContextFactory}
     * @param Projection|null $projection
     */
    public function __construct(
        DependencyFactsInterface $graph,
        NameSpellingIndex $spellings,
        Closure $lookup,
        public readonly ?AssignmentWork $work = null,
        private readonly ?array $stated = null,
        ?array $projection = null,
    ) {
        $this->headers = new HeaderSources($spellings, $projection);
        $this->relations = new DeclarationRelationIndex($graph, $this->nameOf(...), $work);
        $this->collectDeclarations($graph);
        $unstated = $this->unstated;
        $read = $unstated === [] ? $lookup : static fn(string $fqn): ?ExternalSupertypes => isset($unstated[$fqn]) ? null : $lookup($fqn);
        $this->installed = new InstalledFacts($this->relations, $read, $work, $this->headers, $projection['observed'][1] ?? null);
    }

    /**
     * Declared classes whose header nobody stated. The graph may still name some
     * of what they extend or implement; the rest is unknown.
     *
     * @return array<string, true>
     */
    public function unknownHeaders(string ...$classes): array
    {
        return $this->unstated === [] ? [] : array_intersect_key($this->unstated, array_flip($classes));
    }

    public function spellingOf(string $fqn): string
    {
        $this->work?->bytes(\strlen($fqn));

        return $this->headers->spellingOf($fqn);
    }

    /** @return list<string> */
    public function attributesOf(string $fqn): array
    {
        $attributes = $this->relations->attributesOf($fqn);
        if ($attributes !== null) {
            return $attributes;
        }
        $this->work?->bytes(\strlen($fqn));

        return $this->headers->attributes($fqn);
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
        $work?->reserve(\count($traits) + \count($parents) + \count($interfaces), upcoming: 32 * (\count($traits) + \count($parents) + \count($interfaces)));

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
        $this->work?->checkMemory(32 * \count($this->declarations));

        return array_keys($this->declarations);
    }

    public function addImplicitStringable(string $fqn, ClassType $type): void
    {
        $this->relations->addImplicitStringable($fqn, $type);
    }

    /** @return 'implements'|'extends'|null */
    public function implicitRelation(string $fqn): ?string
    {
        return match ($this->declarationOf($fqn)?->type) {
            ClassType::Class_ => 'implements',
            ClassType::Interface_ => 'extends',
            default => null,
        };
    }

    private function collectDeclarations(DependencyFactsInterface $graph): void
    {
        foreach ($graph->getClassLikeDeclarations() as $declaration) {
            $fqn = $this->nameOf($declaration->logical->symbolPath);
            if ($fqn === null) {
                continue;
            }
            if ($this->stated !== null && !isset($this->stated[$fqn])) {
                $this->unstated[$fqn] = true;
                continue;
            }
            $this->recordBody($fqn, $declaration);
            $this->headers->rememberFallback($fqn, $this->implicitRelation($fqn), $this->relations);
            $this->relations->recordDeclarationKind($fqn, $declaration->type);
        }
    }

    private function recordBody(string $fqn, ClassLikeDeclaration $body): void
    {
        if (!$this->hasDeclaration($fqn)) {
            $this->work?->growing(\count($this->declarations));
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
        $fqn = AnalysedDeclarations::fqnFor($path);

        return $fqn === null ? null : $this->spellingOf($fqn);
    }
}
