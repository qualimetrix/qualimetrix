<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\AnalysedDeclarations;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/** Resolves bounded parent and interface ancestry for class contexts.
 * @qmx-threshold coupling.instability 0.818183 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
final class Ancestry
{
    public const int MAX_DEPTH = 256;

    public function __construct(
        private readonly DeclarationRelations $relations,
        private readonly AnalysedDeclarations $analysed,
        private readonly ?AssignmentWork $work = null,
    ) {}

    /**
     * @param array<string, true> $unresolved
     *
     * @return list<string>
     */
    public function parentsOf(string $fqn, array &$unresolved): array
    {
        $phpParents = PhpBuiltinClassHierarchy::extendsOf(...);

        return $this->closure($this->supertypesOf($fqn, $unresolved, $phpParents), $unresolved, $phpParents);
    }

    /**
     * @param list<string> $parents
     * @param array<string, true> $unresolved
     *
     * @return list<string>
     */
    public function interfacesOf(string $fqn, array $parents, array &$unresolved): array
    {
        $unresolved += $this->relations->unknownHeaders($fqn, ...$parents);
        $seeds = $this->directInterfacesOf($fqn);
        $this->work?->reserve(\count($seeds));
        if ($this->relations->isInterface($fqn)) {
            $extended = $this->relations->extendsOf($fqn) ?? [];
            $this->work?->reserve(\count($extended), upcoming: 32 * (\count($seeds) + \count($extended)));
            foreach ($extended as $interface) {
                $seeds[] = $interface;
            }
        } else {
            foreach ($parents as $parent) {
                $inherited = $this->directInterfacesOf($parent);
                $this->work?->reserve(1 + \count($inherited), upcoming: 32 * (\count($seeds) + \count($inherited)));
                foreach ($inherited as $interface) {
                    $seeds[] = $interface;
                }
            }
        }

        return $this->closure(
            $seeds,
            $unresolved,
            PhpBuiltinClassHierarchy::interfacesOf(...),
            $this->relations->implementsMap(),
        );
    }

    public function declarationFacts(string $fqn): ClassLikeDeclaration|ExternalSupertypes|null
    {
        if ($this->relations->hasDeclaration($fqn)) {
            return $this->relations->declarationOf($fqn);
        }
        $facts = $this->relations->installed->lookup($fqn);

        return $facts->declaredSpelling === null ? null : $facts;
    }

    public function classTypeOf(string $fqn): ?ClassType
    {
        $facts = $this->declarationFacts($fqn);

        return $facts instanceof ClassLikeDeclaration ? $facts->type : $facts?->classType;
    }

    public function hasOwnDeclarationFacts(string $fqn): bool
    {
        if ($this->relations->headers->disputed($fqn)) {
            return false;
        }
        if ($this->relations->hasDeclaration($fqn)) {
            return true;
        }
        $this->work?->bytes(\strlen($fqn));

        return PhpBuiltinClassRegistry::canonicalName($fqn) !== null
            || (!$this->relations->installed->known($fqn) && $this->analysed->contains($fqn));
    }

    /**
     * @param list<string> $seeds
     * @param array<string, true> $unresolved
     * @param callable(string): (list<string>|null) $phpAbove
     * @param array<string, list<string>> $alsoAbove
     *
     * @return list<string>
     */
    public function closure(array $seeds, array &$unresolved, callable $phpAbove, array $alsoAbove = []): array
    {
        $result = [];
        // Deduplication, discovery map and one [name, depth] pair per seed.
        $this->work?->reserve(\count($seeds), 4, 384 * \count($seeds));
        $seeds = array_values(array_unique($seeds));
        $discovered = array_fill_keys($seeds, true);
        $queue = array_map(static fn(string $seed): array => [$seed, 1], $seeds);

        for ($cursor = 0; isset($queue[$cursor]); ++$cursor) {
            [$next, $depth] = $queue[$cursor];
            $this->work?->reserve(1, upcoming: 32 * $cursor);
            $result[] = $next;
            $neighbours = $this->supertypesOf($next, $unresolved, $phpAbove, $alsoAbove);
            $this->work?->reserve(\count($neighbours), 3, 224 * \count($neighbours));
            $fresh = array_values(array_unique(array_filter(
                $neighbours,
                static fn(string $neighbour): bool => !isset($discovered[$neighbour]),
            )));
            if ($depth >= self::MAX_DEPTH) {
                $this->work?->reserve(\count($fresh), upcoming: 80 * (\count($unresolved) + 2 * \count($fresh)));
                $unresolved += array_fill_keys($fresh, true);

                continue;
            }
            $this->work?->reserve(\count($fresh), 2, 80 * \count($discovered) + 32 * \count($queue) + 416 * \count($fresh));
            $discovered += array_fill_keys($fresh, true);
            foreach ($fresh as $neighbour) {
                $queue[] = [$neighbour, $depth + 1];
            }
        }

        return $result;
    }

    /**
     * @param array<string, true> $unresolved
     * @param callable(string): (list<string>|null) $phpAbove
     * @param array<string, list<string>> $alsoAbove
     *
     * @return list<string>
     */
    private function supertypesOf(string $fqn, array &$unresolved, callable $phpAbove, array $alsoAbove = []): array
    {
        $this->work?->bytes(\strlen($fqn));
        $phpRelations = $this->relations->headers->fallback($fqn, $phpAbove);
        if (!$this->analysed->contains($fqn) && $phpRelations === null) {
            $this->relations->installed->lookup($fqn);
        }

        return $this->neighbours($fqn, $phpRelations, $alsoAbove[$fqn] ?? [], $unresolved);
    }

    /**
     * @param list<string>|null $phpRelations
     * @param list<string> $also
     * @param array<string, true> $unresolved
     *
     * @return list<string>
     */
    private function neighbours(string $fqn, ?array $phpRelations, array $also, array &$unresolved): array
    {
        $unresolved += $this->relations->unknownHeaders($fqn);
        $above = $this->relations->headers->above($fqn, $this->relations->extendsOf($fqn), $phpRelations);
        if ($above !== null) {
            $this->work?->reserve(\count($above) + \count($also), upcoming: 32 * (\count($above) + \count($also)));

            return [...$above, ...$also];
        }
        if ($also === [] && !$this->analysed->contains($fqn) && !$this->relations->installed->known($fqn)) {
            $this->work?->reserve(1, upcoming: 80 * \count($unresolved));
            $unresolved[$fqn] = true;
        }

        return $also;
    }

    /** @return list<string> */
    private function directInterfacesOf(string $fqn): array
    {
        $declared = $this->relations->implementsOf($fqn);

        if ($declared === []) {
            $this->work?->bytes(\strlen($fqn));
        }

        return $this->relations->headers->directInterfaces($fqn, $declared);
    }
}
