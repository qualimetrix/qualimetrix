<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ResettableVisitorInterface;
use Qualimetrix\Core\Ast\OwnClass;
use Qualimetrix\Core\Ast\OwnObjectVariables;

/**
 * AST visitor for detecting unused private class members.
 *
 * Tracks declarations and usages of private methods, properties, and constants
 * within each class. On leaving a class node, computes unused = declared - used.
 *
 * Handles:
 * - Instance methods via $this->method()
 * - Static methods via self::method() / static::method()
 * - Literal callable arrays [$this, 'method'], [self::class, 'method'], [static::class, 'method'],
 *   [__CLASS__, 'method'] and a proven same-class receiver variable
 * - A member read by name on any other receiver (`$one->method()`): its type may be this class
 * - Properties via $this->prop / self::$prop / static::$prop
 * - Constants via self::CONST / static::CONST
 * - Constructor promoted properties
 * - Magic method awareness (__get/__set skip properties, __call/__callStatic skip methods),
 *   whatever the visibility and letter case of the magic method
 * - Method names compared case-insensitively, as PHP resolves them
 * - A call a private method makes to itself does not count as a usage
 * - A member marked with an attribute that is not PHP's own is not a candidate: {@see ForeignAttribute}
 * - Anonymous class isolation via classStack
 * - Enums are analyzed like classes; interfaces and traits are not
 *
 * Traits:
 * - The bodies of the used traits of this file, nested ones included, count as code of the class.
 * - A trait of another file is recorded by name, and every trait publishes its own uses;
 *   {@see UnusedPrivateCompositionCollector} joins the two after collection.
 *
 * Limitations:
 * - Variable method/property access ($this->$name) not detected
 * - Callable arrays whose method name is not a string literal are not detected
 * - A pair `[$value, 'method']` counts only when $value is proven to be an own object: a pair is
 *   ordinary data more often than a callable
 * - A trait of another file that names the class (`Own::method()`) instead of `self` is not a use
 */
final class UnusedPrivateVisitor extends NodeVisitorAbstract implements ResettableVisitorInterface
{
    use UsageTrackingTrait;
    /** Lowercase, because PHP method names are case-insensitive. */
    private const MAGIC_METHODS = [
        '__construct', '__destruct', '__call', '__callstatic',
        '__get', '__set', '__isset', '__unset',
        '__sleep', '__wakeup', '__serialize', '__unserialize',
        '__tostring', '__invoke', '__debuginfo', '__clone', '__set_state',
    ];

    /**
     * @var array<int, UnusedPrivateClassData>
     */
    private array $classData = [];

    private ?string $currentNamespace = null;

    /**
     * Stack of class positions. Null for anonymous classes, interfaces and traits.
     *
     * @var list<int|null>
     */
    private array $classStack = [];

    /**
     * Trait definitions found in the current file, keyed by FQN.
     *
     * @var array<string, Trait_>
     */
    private array $traitDefinitions = [];

    /**
     * Callable-scoped variables proven to hold an object of the class: {@see OwnObjectVariables},
     * and a variable from the point it is assigned `$this` or `new self` until it is reassigned.
     *
     * @var list<array<string, true>>
     */
    private array $sameClassReceiverScopes = [];

    /**
     * Lowercase names of the enclosing class methods, innermost last; null for
     * methods of classes that are not tracked (anonymous classes).
     *
     * @var list<string|null>
     */
    private array $methodStack = [];

    public function reset(): void
    {
        $this->classData = [];
        $this->currentNamespace = null;
        $this->classStack = [];
        $this->traitDefinitions = [];
        $this->sameClassReceiverScopes = [];
        $this->methodStack = [];
    }

    /**
     * @return array<int, UnusedPrivateClassData>
     */
    public function getClassData(): array
    {
        return $this->classData;
    }

    /**
     * Pre-pass: collect all trait definitions in the file for same-file resolution.
     *
     * @param Node[] $nodes
     */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->traitDefinitions = TraitUsageResolver::collectTraitDefinitions($nodes);

        return null;
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNamespace = $node->name?->toString() ?? '';

            return null;
        }

        // Handle class-like nodes
        if ($this->isClassLikeNode($node)) {
            return $this->enterClassLike($node);
        }

        $currentPosition = $this->getCurrentClassPosition();
        $classData = $currentPosition === null ? null : ($this->classData[$currentPosition] ?? null);

        // Pushed for every callable, tracked or not: leaveNode() pops for every callable.
        if ($node instanceof Node\FunctionLike) {
            $enclosing = $this->sameClassReceiverScopes === [] ? [] : $this->sameClassReceiverScopes[array_key_last($this->sameClassReceiverScopes)];
            $this->sameClassReceiverScopes[] = $classData === null ? [] : OwnObjectVariables::of($node, $classData->qualifiedName(), $enclosing);
        }

        if ($node instanceof ClassMethod) {
            $this->methodStack[] = $classData === null ? null : $node->name->toLowerString();
        }

        if ($classData === null) {
            return null;
        }

        // Track declarations
        if ($node instanceof ClassMethod) {
            $this->trackMethodDeclaration($node, $classData);

            return null;
        }

        $this->trackSameClassReceiverAssignment($node, $classData);

        if ($node instanceof Property) {
            $this->trackPropertyDeclaration($node, $classData);

            return null;
        }

        if ($node instanceof ClassConst) {
            $this->trackConstantDeclaration($node, $classData);

            return null;
        }

        // Track constructor promoted properties
        if ($node instanceof Param && $this->isPromotedPrivateParam($node)) {
            $name = $node->var instanceof Variable && \is_string($node->var->name)
                ? $node->var->name
                : null;
            if ($name !== null && !ForeignAttribute::marks($node->attrGroups)) {
                $classData->declaredProperties[$name] = $node->getStartLine();
            }

            return null;
        }

        // Track usages
        $this->trackUsage(
            $node,
            $classData,
            $this->sameClassReceiverScopes === []
                ? []
                : $this->sameClassReceiverScopes[array_key_last($this->sameClassReceiverScopes)],
            $this->methodStack === [] ? null : $this->methodStack[array_key_last($this->methodStack)],
        );

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        if ($node instanceof Node\FunctionLike) {
            array_pop($this->sameClassReceiverScopes);
        }

        if ($node instanceof ClassMethod) {
            array_pop($this->methodStack);
        }

        if ($this->isClassLikeNode($node)) {
            array_pop($this->classStack);
        }

        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNamespace = null;
        }

        return null;
    }

    private function enterClassLike(Node $node): null
    {
        if ($node instanceof Trait_ && $node->name !== null) {
            $facts = $this->register($node, $node->name->toString(), isTrait: true);
            (new TraitUsageResolver($this->traitDefinitions))->resolveTrait($node, $facts);
        }

        if ($node instanceof Interface_ || $node instanceof Trait_) {
            $this->classStack[] = null;

            return null;
        }

        // Skip anonymous classes
        if ($node instanceof Class_ && $node->name === null) {
            $this->classStack[] = null;

            return null;
        }

        $className = match (true) {
            $node instanceof Class_ && $node->name !== null => $node->name->toString(),
            $node instanceof Enum_ => $node->name?->toString(),
            default => null,
        };

        if ($className === null) {
            $this->classStack[] = null;

            return null;
        }

        $this->classStack[] = $node->getStartFilePos();
        $data = $this->register($node, $className, isTrait: false);
        if ($node instanceof Class_ || $node instanceof Enum_) {
            (new TraitUsageResolver($this->traitDefinitions))->resolve($node->stmts, $data);
        }

        return null;
    }

    private function register(Node $node, string $name, bool $isTrait): UnusedPrivateClassData
    {
        return $this->classData[$node->getStartFilePos()] = new UnusedPrivateClassData(
            namespace: $this->currentNamespace,
            className: $name,
            line: $node->getStartLine(),
            startFilePos: $node->getStartFilePos(),
            isTrait: $isTrait,
        );
    }

    private function trackMethodDeclaration(ClassMethod $node, UnusedPrivateClassData $data): void
    {
        $lowerName = $node->name->toLowerString();
        $data->noteMethodDeclaration($lowerName);

        if (!$node->isPrivate() || \in_array($lowerName, self::MAGIC_METHODS, true) || ForeignAttribute::marks($node->attrGroups)) {
            return;
        }

        $data->declaredMethods[$node->name->toString()] = $node->getStartLine();
    }

    private function trackPropertyDeclaration(Property $node, UnusedPrivateClassData $data): void
    {
        if (!$node->isPrivate() || ForeignAttribute::marks($node->attrGroups)) {
            return;
        }

        foreach ($node->props as $prop) {
            $data->declaredProperties[$prop->name->toString()] = $node->getStartLine();
        }
    }

    private function trackConstantDeclaration(ClassConst $node, UnusedPrivateClassData $data): void
    {
        if (!$node->isPrivate() || ForeignAttribute::marks($node->attrGroups)) {
            return;
        }

        foreach ($node->consts as $const) {
            $data->declaredConstants[$const->name->toString()] = $node->getStartLine();
        }
    }

    private function isPromotedPrivateParam(Param $node): bool
    {
        return ($node->flags & Class_::MODIFIER_PRIVATE) !== 0;
    }

    private function isClassLikeNode(Node $node): bool
    {
        return $node instanceof Class_
            || $node instanceof Interface_
            || $node instanceof Enum_
            || $node instanceof Trait_;
    }

    private function getCurrentClassPosition(): ?int
    {
        if ($this->classStack === []) {
            return null;
        }

        return $this->classStack[array_key_last($this->classStack)];
    }

    private function trackSameClassReceiverAssignment(Node $node, UnusedPrivateClassData $data): void
    {
        if (!$node instanceof Assign
            || !$node->var instanceof Variable
            || !\is_string($node->var->name)
            || $node->var->name === 'this'
            || $this->sameClassReceiverScopes === []
        ) {
            return;
        }

        $scopeIndex = array_key_last($this->sameClassReceiverScopes);
        $name = $node->var->name;
        if (OwnClass::holdsObject($node->expr, $data->qualifiedName())) {
            $this->sameClassReceiverScopes[$scopeIndex][$name] = true;

            return;
        }

        unset($this->sameClassReceiverScopes[$scopeIndex][$name]);
    }
}
