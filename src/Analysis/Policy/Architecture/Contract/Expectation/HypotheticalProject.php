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
     * @param list<ClassLikeDeclaration> $declarations the classes of the project and the package classes with stated facts
     * @param non-empty-list<string> $classes the classes whose layers are asked for
     * @param list<string> $stated the classes whose parents, interfaces and attributes are all in the dependencies
     * @param list<string> $external the package classes among the declarations: a real run knows no link of theirs
     * @param list<string> $links the dependencies in words, the asked ones first
     * @param int $asked how many of the links are asked about, by one case or by several that share the project
     */
    public function __construct(
        public array $dependencies,
        public array $declarations,
        public array $classes,
        public array $stated,
        public array $external = [],
        public array $links = [],
        public int $asked = 0,
    ) {}

    /** @return list<SymbolPath> */
    public function universe(): array
    {
        return array_map(
            static fn(ClassLikeDeclaration $declaration): SymbolPath => $declaration->logical->symbolPath,
            $this->asAnalysed()->declarations,
        );
    }

    /** What a real run would see: the stated facts of a package class count for layers and are judged by nobody. */
    public function asAnalysed(): self
    {
        if ($this->external === []) {
            return $this;
        }
        $isAnalysed = fn(SymbolPath $path): bool => !\in_array(self::nameOf($path), $this->external, true);

        return new self(
            array_values(array_filter($this->dependencies, static fn($dependency): bool => $isAnalysed($dependency->sourceLogical()))),
            array_values(array_filter($this->declarations, static fn(ClassLikeDeclaration $declaration): bool => $isAnalysed($declaration->logical->symbolPath))),
            $this->classes,
            $this->stated,
            links: $this->links,
            asked: $this->asked,
        );
    }

    /** @return non-empty-list<string> the asked classes and both ends of every judged link */
    public function ends(): array
    {
        $ends = $this->classes;
        foreach ($this->asAnalysed()->dependencies as $dependency) {
            array_push($ends, self::nameOf($dependency->sourceLogical()), self::nameOf($dependency->targetLogical()));
        }

        return array_values(array_unique($ends));
    }

    /** The same project with only some of its asked links, for a judgement that cannot carry them all at once. */
    public function withOnly(int ...$asked): self
    {
        return new self(
            array_values(array_filter($this->dependencies, fn(int $index): bool => \in_array($index + 1, $asked, true) || $index >= $this->asked, \ARRAY_FILTER_USE_KEY)),
            $this->declarations,
            $this->classes,
            $this->stated,
            $this->external,
            $this->links,
            $this->asked,
        );
    }

    private static function nameOf(SymbolPath $path): string
    {
        return ltrim($path->namespace . '\\' . $path->type, '\\');
    }
}
