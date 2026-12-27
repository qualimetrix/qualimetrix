<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction;

use PhpParser\Node\PropertyHook;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;

final class DependencyContext
{
    /** @var array<int, true> Setters are visited after their owning property or promoted parameter. */
    private array $visibleSetters = [];
    private bool $insideAnonymousMember = false;

    public function __construct(
        private readonly DependencyResolver $resolver,
        private readonly DependencyRecorder $recorder,
        private readonly bool $nestedNamedClass,
        private readonly int $enclosingAnonymousDepth,
    ) {}

    public function registerVisibleSetter(PropertyHook $hook): void
    {
        $this->visibleSetters[spl_object_id($hook)] = true;
    }

    public function isVisibleSetter(PropertyHook $hook): bool
    {
        return isset($this->visibleSetters[spl_object_id($hook)]);
    }

    /**
     * Adds a dependency with an already-resolved target class name.
     * Skips self-references automatically.
     */
    public function addDependency(string $resolvedTargetClass, DependencyType $type, int $line): void
    {
        $this->recorder->addDependency($resolvedTargetClass, $type, $line);
    }

    /** @param list<array{string, int}> $sites Resolved targets and source lines. */
    public function addDocumentedTypes(array $sites): void
    {
        foreach ($sites as [$target, $line]) {
            $this->addDependency($target, DependencyType::Docblock, $line);
        }
    }

    public function addTypeDependency(
        string $resolvedTargetClass,
        DependencyType $position,
        TypeShape $shape,
        int $line,
        bool $isSignature,
    ): void {
        $this->recorder->addTypeDependency($resolvedTargetClass, $position, $shape, $line, $isSignature && !$this->insideAnonymousMember);
    }

    public function addAttributeDependency(string $resolvedTargetClass, AttributeSite $site, int $line): void
    {
        $this->recorder->addAttributeDependency($resolvedTargetClass, $site, $line);
    }

    public function addClassLikeDependency(string $resolvedTargetClass, DependencyType $type, int $line): void
    {
        $this->recorder->addClassLikeDependency($resolvedTargetClass, $type, $line);
    }

    /**
     * An interface cannot be declared inside an anonymous class, so its parent
     * edge never carries the nested-anonymous declaration fact.
     */
    public function addInterfaceParent(string $resolvedParentInterface, int $line): void
    {
        $this->recorder->addInterfaceParent($resolvedParentInterface, $line);
    }

    public function classHeaderAttributeSite(): AttributeSite
    {
        return $this->nestedNamedClass ? AttributeSite::NestedClass : AttributeSite::ClassHeader;
    }

    /**
     * Called by the visitor immediately before a call it knows will produce a
     * declaration edge of a nested anonymous class. Pair with
     * {@see stopDescribingNestedAnonymousClass()} once that call returns.
     */
    public function startDescribingNestedAnonymousClass(int $depth): void
    {
        // A named declaration inside an anonymous class owns its own member types.
        $this->insideAnonymousMember = $depth > $this->enclosingAnonymousDepth;
        $this->recorder->startDescribingNestedAnonymousClass();
    }

    /**
     * Ends the span opened by {@see startDescribingNestedAnonymousClass()},
     * or is a no-op if that span was never entered for this call.
     */
    public function stopDescribingNestedAnonymousClass(): void
    {
        $this->insideAnonymousMember = false;
        $this->recorder->stopDescribingNestedAnonymousClass();
    }

    /**
     * Called by the visitor around a dispatch it makes inside an attribute's
     * arguments. Pair with {@see stopRecordingAttributeArguments()}.
     */
    public function startRecordingAttributeArguments(): void
    {
        $this->recorder->startRecordingAttributeArguments();
    }

    public function stopRecordingAttributeArguments(): void
    {
        $this->recorder->stopRecordingAttributeArguments();
    }

    public function recorder(): DependencyRecorder
    {
        return $this->recorder;
    }

    public function getResolver(): DependencyResolver
    {
        return $this->resolver;
    }

}
