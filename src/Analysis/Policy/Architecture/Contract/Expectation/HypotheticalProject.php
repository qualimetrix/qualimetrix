<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Core\Symbol\SymbolPath;

/** The whole code one expectation case is judged against. */
final readonly class HypotheticalProject
{
    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations every class of the project; packages are not among them
     * @param list<string> $classes the classes whose layers are asked for
     * @param list<string> $stated the classes whose parents, interfaces and attributes are all in the dependencies
     * @param list<string> $links the dependencies in words, the asked ones first
     * @param int $asked how many of the links are asked about, by one case or by several that share the project
     */
    public function __construct(
        public array $dependencies,
        public array $declarations,
        public array $classes,
        public array $stated,
        public array $links = [],
        public int $asked = 0,
    ) {}

    /** @return list<SymbolPath> */
    public function universe(): array
    {
        return array_map(
            static fn(ClassLikeDeclaration $declaration): SymbolPath => $declaration->logical->symbolPath,
            $this->declarations,
        );
    }

    /** The same project with only some of its asked links, for a judgement that cannot carry them all at once. */
    public function withOnly(int ...$asked): self
    {
        return new self(
            array_values(array_filter($this->dependencies, fn(Dependency $dependency): bool => \in_array($dependency->location->line(), $asked, true)
                || $dependency->location->line() > $this->asked)),
            $this->declarations,
            $this->classes,
            $this->stated,
            $this->links,
            $this->asked,
        );
    }
}
