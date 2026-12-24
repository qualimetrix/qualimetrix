<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;

/** What installed packages declare. Null stands for a class no package declares, or whose file could not be read. */
final readonly class PackageTypes
{
    public function __construct(public ExternalSupertypeSourceInterface $source) {}

    /** The name as its declaration spells it. */
    public function nameOf(string $class): ?string
    {
        return $this->source->isConfigured() ? $this->source->supertypesOf($class)->declaredSpelling : null;
    }

    /** Knows the types of PHP as well. */
    public function isInterface(string $class): ?bool
    {
        return PhpBuiltinClassHierarchy::isInterface($class)
            ?? ($this->nameOf($class) === null ? null : $this->source->supertypesOf($class)->classType?->isInterface());
    }

    /** @return list<string>|null the parent, interfaces and traits */
    public function above(string $class): ?array
    {
        if ($this->nameOf($class) === null) {
            return null;
        }
        $facts = $this->source->supertypesOf($class);

        return [...(array) $facts->parent, ...$facts->interfaces, ...$facts->traits];
    }
}
