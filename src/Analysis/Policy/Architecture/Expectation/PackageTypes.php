<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;

/** Types no expectation file can state: those of PHP and of installed packages. */
final readonly class PackageTypes
{
    public function __construct(public ExternalSupertypeSourceInterface $source, private ClassOriginInterface $origin) {}

    /** Whether a package owns the class, read or not. */
    public function own(string $class): bool
    {
        return $this->origin->belongsToPackage($class);
    }

    /** Null when neither PHP nor a package that could be read declares the class. */
    public function isInterface(string $class): ?bool
    {
        return PhpBuiltinClassHierarchy::isInterface($class)
            ?? ($this->own($class) ? $this->source->supertypesOf($class)->classType?->isInterface() : null);
    }

    /** @return list<string>|null the parent, interfaces and traits; null as above */
    public function above(string $class): ?array
    {
        if (PhpBuiltinClassHierarchy::isInterface($class) !== null) {
            return [];
        }
        if ($this->isInterface($class) === null) {
            return null;
        }
        $facts = $this->source->supertypesOf($class);

        return [...(array) $facts->parent, ...$facts->interfaces, ...$facts->traits];
    }
}
