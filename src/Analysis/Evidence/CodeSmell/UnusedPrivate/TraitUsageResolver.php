<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use Qualimetrix\Core\Ast\OwnObjectVariables;
use Qualimetrix\Core\Ast\ResolvedName;

/**
 * Resolves same-file trait usages for unused private member detection.
 *
 * When a class uses a trait defined in the same file, this resolver scans the trait's
 * method bodies for member references ($this->method(), $this->prop, self::CONST, a literal
 * callable or callable text, etc.) and records them in the class's usage sets to prevent false positives. A method the trait
 * declares abstract is used too: the class must implement it. A magic method the trait declares
 * (__call, __get, ...) switches the class's magic-access protection on.
 *
 * Supports recursive trait resolution (trait using another trait in the same file)
 * with cycle detection. A trait of another file is recorded by name for {@see UnusedPrivateCompositionCollector}.
 */
final readonly class TraitUsageResolver
{
    use UsageTrackingTrait;
    /**
     * @param array<string, Trait_> $traitDefinitions Same-file trait definitions keyed by FQN
     */
    public function __construct(
        private array $traitDefinitions,
    ) {}

    /**
     * Resolve trait usages for a class/enum and record member references in the class data.
     *
     * @param Node\Stmt[] $classStmts Statements of the class/enum body
     * @param UnusedPrivateClassData $data Class data to record usages into
     */
    public function resolve(array $classStmts, UnusedPrivateClassData $data): void
    {
        $this->resolveRecursive($classStmts, $data, []);
    }

    /** Record what a trait itself and the traits it uses reference, for the classes of other files. */
    public function resolveTrait(Trait_ $trait, UnusedPrivateClassData $data): void
    {
        $this->scanTraitForUsages($trait, $data);
        $this->resolveRecursive($trait->stmts, $data, [$this->getTraitFqn($trait)]);
    }

    /**
     * Recursively resolve trait usages, tracking already-resolved traits to prevent cycles.
     *
     * @param Node\Stmt[] $stmts Class or trait statements
     * @param list<string> $resolvedFqns FQNs already resolved (cycle prevention)
     */
    private function resolveRecursive(array $stmts, UnusedPrivateClassData $data, array $resolvedFqns): void
    {
        foreach ($stmts as $stmt) {
            if (!$stmt instanceof TraitUse) {
                continue;
            }

            foreach ($stmt->traits as $traitName) {
                $traitNode = $this->findTraitDefinition($traitName);
                if ($traitNode === null) {
                    $data->traitsElsewhere[ResolvedName::className($traitName) ?? $traitName->toString()] = true;

                    continue;
                }

                $traitFqn = $this->getTraitFqn($traitNode);
                if (\in_array($traitFqn, $resolvedFqns, true)) {
                    continue; // Prevent infinite recursion
                }

                $resolvedFqns[] = $traitFqn;

                // Scan trait method bodies for usages
                $this->scanTraitForUsages($traitNode, $data);

                // Recursively resolve traits used by this trait
                $this->resolveRecursive($traitNode->stmts, $data, $resolvedFqns);
            }
        }
    }

    /**
     * Find a trait definition by the class-position name resolved before collection.
     */
    private function findTraitDefinition(Name $traitName): ?Trait_
    {
        $requestedName = ResolvedName::className($traitName);
        if ($requestedName === null) {
            return null;
        }

        foreach ($this->traitDefinitions as $fqn => $trait) {
            if (ResolvedName::sameClass($fqn, $requestedName)) {
                return $trait;
            }
        }

        return null;
    }

    /**
     * Scan every member of a trait for member usages ($this->method(), self::CONST, etc.): method
     * bodies, property hooks, and the values of properties and constants.
     */
    private function scanTraitForUsages(Trait_ $trait, UnusedPrivateClassData $data): void
    {
        foreach ($trait->getMethods() as $method) {
            $data->noteMethodDeclaration($method->name->toString());
            if ($method->isAbstract()) {
                $data->usedMethods[$method->name->toLowerString()] = true;
            }
        }
        $this->scanScope($trait->stmts, $data, []);
    }

    /**
     * Tracks every node, parameter defaults and attributes included, each with the own-object
     * variables of the function it runs in ({@see OwnObjectVariables}); a nested class body belongs
     * to another class. The class visitor's flow-sensitive `$v = new self` tracking is not applied,
     * so a variable assigned an own object more than once is no receiver here.
     *
     * @param array<Node> $nodes
     * @param array<string, true> $receivers
     */
    private function scanScope(array $nodes, UnusedPrivateClassData $data, array $receivers): void
    {
        foreach ($nodes as $node) {
            $this->trackUsage($node, $data, $receivers);
            if ($node instanceof ClassLike) {
                continue;
            }
            $inner = $node instanceof FunctionLike ? OwnObjectVariables::of($node, $data->qualifiedName(), $receivers) : $receivers;
            $properties = get_object_vars($node);
            foreach ($node->getSubNodeNames() as $name) {
                $value = $properties[$name] ?? null;
                $this->scanScope(array_filter(\is_array($value) ? $value : [$value], static fn(mixed $child): bool => $child instanceof Node), $data, $inner);
            }
        }
    }

    private function getTraitFqn(Trait_ $trait): string
    {
        $shortName = $trait->name?->toString() ?? '';
        foreach ($this->traitDefinitions as $fqn => $t) {
            if ($t === $trait) {
                return $fqn;
            }
        }

        return $shortName;
    }

    /**
     * Collect the trait definitions of a file's root AST nodes. A name declared twice is left to
     * {@see ReadTraits}, which takes every declaration.
     *
     * @param Node[] $rootNodes Root AST nodes of the file
     *
     * @return array<string, Trait_> Trait definitions keyed by FQN
     */
    public static function collectTraitDefinitions(array $rootNodes): array
    {
        $definitions = [];
        $finder = new NodeFinder();
        $traits = $finder->findInstanceOf($rootNodes, Trait_::class);

        foreach ($traits as $trait) {
            \assert($trait instanceof Trait_);
            if ($trait->name === null) {
                continue;
            }

            $namespace = self::resolveTraitNamespace($trait, $rootNodes);
            $shortName = $trait->name->toString();
            $fqn = ($namespace !== null && $namespace !== '')
                ? $namespace . '\\' . $shortName
                : $shortName;

            $definitions[$fqn][] = $trait;
        }

        return array_map(
            static fn(array $declarations): Trait_ => $declarations[0],
            array_filter($definitions, static fn(array $declarations): bool => \count($declarations) === 1),
        );
    }

    /**
     * Resolve the namespace for a trait node by finding its enclosing namespace in the AST.
     *
     * @param Node[] $rootNodes
     */
    private static function resolveTraitNamespace(Trait_ $trait, array $rootNodes): ?string
    {
        foreach ($rootNodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_) {
                foreach ($node->stmts as $stmt) {
                    if ($stmt === $trait) {
                        return $node->name?->toString() ?? '';
                    }
                }
            }
        }

        return null;
    }
}
