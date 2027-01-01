<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Represents a single dependency from one class to another.
 *
 * A dependency captures the relationship between a source class and a target class,
 * including the type of dependency and its location in the source code.
 *
 * @qmx-threshold coupling.cbo 31 -- Reach searches, graph queries and direction witnesses share physical occurrences to preserve source identity.
 */
final readonly class Dependency
{
    private const int NESTED_ANONYMOUS = 1;
    private const int INTERFACE_PARENT = 2;
    private const int SIGNATURE_TYPE = 4;

    public ?TypeShape $shape;
    public ?AttributeSite $attributeSite;
    public bool $describesNestedAnonymousClass;
    public bool $interfaceExtends;

    /**
     * @param DeclarationPath $source Exact source declaration identity
     * @param LogicalClassPath $logicalSource Canonicalization can change this projection independently of the declaration.
     * @param LogicalClassPath $target Logical class identity of the dependency target
     * @param DependencyType $type The type of dependency relationship
     * @param DependencyLocationInterface $location Where in the source code this dependency occurs
     * @param TypeShape|AttributeSite|null $syntax Type syntax and attribute placement are mutually exclusive
     *                                             on a single occurrence, including after worker transfer.
     * @param int $facts Occurrence facts retained together when the graph canonicalizes endpoints.
     *                   Declaration readers skip nested anonymous declarations and distinguish
     *                   interface parents from class parents; coupling still sees all three.
     */
    private function __construct(
        public DeclarationPath $source,
        private LogicalClassPath $logicalSource,
        public LogicalClassPath $target,
        public DependencyType $type,
        public DependencyLocationInterface $location,
        TypeShape|AttributeSite|null $syntax,
        private int $facts = 0,
    ) {
        [$this->shape, $this->attributeSite, $this->describesNestedAnonymousClass, $this->interfaceExtends] = self::occurrenceFacts($syntax, $facts);
    }

    public static function ofKind(
        DeclarationPath $source,
        LogicalClassPath $target,
        DependencyType $type,
        DependencyLocationInterface $location,
    ): self {
        return new self($source, new LogicalClassPath($source->logical), $target, $type, $location, null);
    }

    public static function ofType(
        DeclarationPath $source,
        LogicalClassPath $target,
        DependencyType $position,
        DependencyLocationInterface $location,
        TypeShape $shape,
        bool $isSignature = false,
    ): self {
        return new self($source, new LogicalClassPath($source->logical), $target, $position, $location, $shape, $isSignature ? self::SIGNATURE_TYPE : 0);
    }

    /** @qmx-ignore code-smell.boolean-argument -- The boolean records observed nested-declaration provenance on an immutable edge. */
    public static function ofAttribute(
        DeclarationPath $source,
        LogicalClassPath $target,
        DependencyLocationInterface $location,
        AttributeSite $site,
        bool $describesNestedAnonymousClass,
    ): self {
        return new self(
            $source,
            new LogicalClassPath($source->logical),
            $target,
            DependencyType::Attribute,
            $location,
            $site,
            $describesNestedAnonymousClass ? self::NESTED_ANONYMOUS : 0,
        );
    }

    /** @qmx-ignore code-smell.boolean-argument -- Both booleans preserve independent observed declaration facts on an immutable edge. */
    public static function ofClassLike(
        DeclarationPath $source,
        LogicalClassPath $target,
        DependencyType $type,
        DependencyLocationInterface $location,
        bool $describesNestedAnonymousClass,
        bool $interfaceExtends,
    ): self {
        return new self(
            $source,
            new LogicalClassPath($source->logical),
            $target,
            $type,
            $location,
            null,
            ($describesNestedAnonymousClass ? self::NESTED_ANONYMOUS : 0) | ($interfaceExtends ? self::INTERFACE_PARENT : 0),
        );
    }

    public function withLogicalEndpoints(LogicalClassPath $source, LogicalClassPath $target): self
    {
        return new self(
            $this->source,
            $source,
            $target,
            $this->type,
            $this->location,
            $this->shape ?? $this->attributeSite,
            $this->facts,
        );
    }

    /** Direct heritage or a public/protected native type of the named declaration. */
    public function isSignature(): bool
    {
        return ($this->facts & self::SIGNATURE_TYPE) !== 0 || (!$this->describesNestedAnonymousClass
            && \in_array($this->type, [DependencyType::Extends, DependencyType::Implements], true));
    }

    /**
     * Returns true if this dependency creates strong coupling.
     */
    public function isStrongCoupling(): bool
    {
        return $this->type->isStrongCoupling();
    }

    /**
     * Returns human-readable representation of this dependency.
     */
    public function toString(): string
    {
        return \sprintf(
            '%s %s %s at %s',
            $this->sourceLogical()->toString(),
            $this->type->description(),
            $this->targetLogical()->toString(),
            $this->location->toString(),
        );
    }

    /** Logical source projection used by graph and coupling consumers. */
    public function sourceLogical(): SymbolPath
    {
        return $this->logicalSource->symbolPath;
    }

    /** Logical target projection used by graph and coupling consumers. */
    public function targetLogical(): SymbolPath
    {
        return $this->target->symbolPath;
    }

    /** @return array{?TypeShape, ?AttributeSite, bool, bool} */
    private static function occurrenceFacts(TypeShape|AttributeSite|null $syntax, int $facts): array
    {
        return [
            $syntax instanceof TypeShape ? $syntax : null,
            $syntax instanceof AttributeSite ? $syntax : null,
            ($facts & self::NESTED_ANONYMOUS) !== 0,
            ($facts & self::INTERFACE_PARENT) !== 0,
        ];
    }

    /**
     * A temporary tuple avoids retaining a PHP property table per worker occurrence.
     *
     * @return array{DeclarationPath, LogicalClassPath, LogicalClassPath, DependencyType, DependencyLocationInterface, TypeShape|AttributeSite|null, int}
     */
    public function __serialize(): array
    {
        return [$this->source, $this->logicalSource, $this->target, $this->type, $this->location, $this->shape ?? $this->attributeSite, $this->facts];
    }

    /** @param array{DeclarationPath, LogicalClassPath, LogicalClassPath, DependencyType, DependencyLocationInterface, TypeShape|AttributeSite|null, int} $data */
    public function __unserialize(array $data): void
    {
        [$this->source, $this->logicalSource, $this->target, $this->type, $this->location, $syntax, $this->facts] = $data;
        [$this->shape, $this->attributeSite, $this->describesNestedAnonymousClass, $this->interfaceExtends] = self::occurrenceFacts($syntax, $this->facts);
    }
}
