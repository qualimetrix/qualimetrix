<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock\DocblockScope;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler\ClassLikeHandler;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler\DependencyHandlerTable;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationKey;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\FileDeclarationIndex;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Visitor that collects all class dependencies from AST.
 *
 * Detects every dependency position and preserves syntax facts separately:
 * - Extends, Implements, TraitUse
 * - New, StaticCall, StaticPropertyFetch, ClassConstFetch
 * - TypeHint, PropertyType and ConstantType, each with its type shape
 * - Catch, Instanceof
 * - Attribute, with the declaration site and nesting preserved
 * - AttributeArgument, for native usages inside an attribute's arguments
 * - Docblock, for documented types even inside an attribute's arguments
 *
 * Named class-like declarations travel beside edges so declarations without
 * dependencies retain their kind and direct-body Stringable facts.
 *
 * Note: closures/arrow functions declared outside any enclosing class (e.g.
 * at file top level, backing a "global function") have no owning symbol —
 * their dependencies are not tracked, matching how top-level `function`
 * declarations are handled. See `FunctionLikeHandler` for signature extraction.
 */
final class DependencyVisitor extends NodeVisitorAbstract implements DependencyTraversalParticipantInterface
{
    private ?RelativePath $file = null;
    private ?FileDeclarationIndex $declarationIndex = null;
    private ?string $currentNamespace = null;
    private ?string $currentClass = null;
    private ?DependencyContext $currentContext = null;

    /**
     * Counts nested anonymous-class scopes the traversal is currently inside
     * (0 = not inside one). Raised in {@see consumeAnonymousClass()}, lowered
     * in {@see leaveNode()}. An anonymous class never resets $currentContext
     * (see below), so its trait uses and attribute sites describe the
     * anonymous class rather than $currentContext — see
     * {@see dispatchInCurrentContext()}.
     */
    private int $anonymousClassDepth = 0;

    /**
     * Counts the attributes whose arguments the traversal is currently inside
     * for the current named declaration. A counter, not a flag: a closure in
     * an argument can carry attributes of its own, and leaving the inner one
     * must not end the outer span. A named class declared inside an argument
     * starts its own count — its edges are not the outer declaration's
     * attribute arguments.
     */
    private int $attributeArgumentDepth = 0;

    /** @var list<Dependency> */
    private array $dependencies = [];

    /** @var list<ClassLikeDeclaration> */
    private array $classLikeDeclarations = [];

    /** @var list<array{?string, ?DependencyContext, int}> */
    private array $classStack = [];

    private readonly DependencyHandlerTable $handlers;
    private readonly DocblockScope $docblocks;

    /**
     * Held and invoked directly rather than through `$handlers` — see
     * {@see DependencyHandlerTable} for why a class-like node cannot be
     * looked up by the generic dispatch table.
     */
    private readonly ClassLikeHandler $classLikeHandler;

    public function __construct(
        DocumentedTypeSyntaxInterface $syntax,
        ?DependencyResolver $resolver = null,
        ?DependencyHandlerTable $handlers = null,
        ?ClassLikeHandler $classLikeHandler = null,
    ) {
        $this->resolver = $resolver ?? new DependencyResolver();
        $this->handlers = $handlers ?? new DependencyHandlerTable();
        $this->classLikeHandler = $classLikeHandler ?? new ClassLikeHandler();
        $this->docblocks = new DocblockScope($syntax);
    }

    /**
     * Initializes the visitor for a new file.
     */
    public function beginFile(RelativePath $file, FileDeclarationIndex $index): void
    {
        $this->file = $file;
        $this->declarationIndex = $index;
        $this->reset();
    }

    /**
     * Resets the visitor state between files.
     *
     * Called automatically by beginFile().
     */
    public function reset(): void
    {
        $this->docblocks->reset();
        $this->dependencies = [];
        $this->classLikeDeclarations = [];
        $this->classStack = [];
        $this->currentNamespace = null;
        $this->currentClass = null;
        $this->currentContext = null;
        $this->anonymousClassDepth = 0;
        $this->attributeArgumentDepth = 0;
    }

    /**
     * Returns all collected dependencies.
     *
     * @return list<Dependency>
     */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    /** @return list<ClassLikeDeclaration> */
    public function classLikeDeclarations(): array
    {
        return $this->classLikeDeclarations;
    }

    private readonly DependencyResolver $resolver;

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Attribute) {
            // The attribute's name edge is recorded by its declaration's
            // handler before the traversal descends; only arguments follow.
            ++$this->attributeArgumentDepth;
        }

        $handled = $this->consumeNamespace($node)
            || $this->enterNamedClassLike($node)
            || $this->consumeAnonymousClass($node);

        $this->docblocks->enter($node, $this->currentContext);
        if (!$handled) {
            $this->dispatchInCurrentContext($node);
        }

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        $this->docblocks->leave($node);
        if ($node instanceof Attribute) {
            --$this->attributeArgumentDepth;

            return null;
        }

        if (!$node instanceof ClassLike) {
            return null;
        }

        if ($node->name === null) {
            // Anonymous class: it never set currentClass/currentContext on
            // enter (see consumeAnonymousClass()), so only the depth counter
            // needs unwinding here.
            if ($this->anonymousClassDepth > 0) {
                --$this->anonymousClassDepth;
            }

            return null;
        }

        if ($this->currentContext !== null) {
            $recorder = $this->currentContext->recorder();
            array_push($this->dependencies, ...$recorder->dependencies());
            $declaration = $recorder->classLikeDeclaration();
            if ($declaration !== null) {
                $this->classLikeDeclarations[] = $declaration;
            }
        }
        [$this->currentClass, $this->currentContext, $this->attributeArgumentDepth] = array_pop($this->classStack) ?? [null, null, 0];

        return null;
    }

    private function consumeNamespace(Node $node): bool
    {
        if ($node instanceof Namespace_) {
            $this->currentNamespace = $node->name?->toString();

            return true;
        }

        return false;
    }

    private function enterNamedClassLike(Node $node): bool
    {
        if (!$node instanceof ClassLike || $node->name === null) {
            return false;
        }

        $nestedNamedClass = $this->currentContext !== null;
        $this->classStack[] = [$this->currentClass, $this->currentContext, $this->attributeArgumentDepth];
        $this->attributeArgumentDepth = 0;
        $className = $node->name->toString();
        $this->currentClass = $this->currentNamespace !== null
            ? $this->currentNamespace . '\\' . $className
            : $className;

        if ($this->file === null || $this->declarationIndex === null) {
            throw new LogicException('DependencyVisitor requires a relative file path and declaration index before traversing declarations');
        }

        $logical = SymbolPath::fromClassFqn($this->currentClass);
        $this->currentContext = new DependencyContext(
            $this->resolver,
            new DependencyRecorder(
                $this->file,
                DeclarationPath::of(
                    $logical,
                    $this->file,
                    $this->declarationIndex->ordinalOf(DeclarationKey::forLogical($logical), $node->getStartFilePos()),
                ),
            ),
            $nestedNamedClass,
        );
        $this->classLikeHandler->handle($node, $this->currentContext);

        return true;
    }

    private function consumeAnonymousClass(Node $node): bool
    {
        if (!$node instanceof Class_ || $node->name !== null || $this->currentContext === null) {
            return false;
        }

        // The anonymous class has no declaration identity of its own, so its
        // header edges (extends/implements/attributes) land on $currentContext
        // regardless. Mark them as such for the duration of this call only —
        // see DependencyContext::$describesNestedAnonymousClass.
        $this->currentContext->startDescribingNestedAnonymousClass();
        $this->classLikeHandler->handle($node, $this->currentContext);
        $this->currentContext->stopDescribingNestedAnonymousClass();

        ++$this->anonymousClassDepth;

        return true;
    }

    private function dispatchInCurrentContext(Node $node): void
    {
        if ($this->currentClass === null || $this->currentContext === null) {
            return;
        }

        // Only the recorder's attribute and class-like operations read this
        // provenance; ordinary usages keep their existing dependency semantics.
        if ($this->anonymousClassDepth > 0) {
            $this->currentContext->startDescribingNestedAnonymousClass();
        }
        if ($this->attributeArgumentDepth > 0) {
            $this->currentContext->startRecordingAttributeArguments();
        }
        $this->handlers->dispatch($node, $this->currentContext);
        $this->currentContext->stopDescribingNestedAnonymousClass();
        $this->currentContext->stopRecordingAttributeArguments();
    }
}
