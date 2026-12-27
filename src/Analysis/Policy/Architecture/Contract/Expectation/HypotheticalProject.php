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
     * @param non-empty-list<string> $classes the classes whose layers are asked for
     * @param list<string> $stated the classes whose parents, interfaces and attributes are all in the dependencies
     * @param list<string> $links the dependencies in words, the asked ones first
     * @param int $asked how many of the links are asked about, by one case or by several that share the project
     * @param list<int> $unknownSignatures native links probed as visible because their visibility was unstated
     */
    public function __construct(
        public array $dependencies,
        public array $declarations,
        public array $classes,
        public array $stated,
        public array $links = [],
        public int $asked = 0,
        public array $unknownSignatures = [],
    ) {}

    /** @return list<SymbolPath> */
    public function universe(): array
    {
        return array_map(
            static fn(ClassLikeDeclaration $declaration): SymbolPath => $declaration->logical->symbolPath,
            $this->declarations,
        );
    }

    /** @return non-empty-list<string> the asked classes and both ends of every judged link */
    public function ends(): array
    {
        $ends = $this->classes;
        foreach ($this->dependencies as $dependency) {
            array_push($ends, self::nameOf($dependency->sourceLogical()), self::nameOf($dependency->targetLogical()));
        }

        return array_values(array_unique($ends));
    }

    /** @return array<string, list<string>> stated class => its parent, interfaces and traits */
    public function supertypes(): array
    {
        $above = array_fill_keys($this->stated, []);
        foreach ($this->dependencies as $dependency) {
            $source = self::nameOf($dependency->sourceLogical());
            if (isset($above[$source]) && \in_array($dependency->type->value, ['extends', 'implements', 'trait_use'], true)) {
                $above[$source][] = self::nameOf($dependency->targetLogical());
            }
        }

        return $above;
    }

    /** The same project with only some of its asked links, for a judgement that cannot carry them all at once. */
    public function withOnly(int ...$asked): self
    {
        return new self(
            array_values(array_filter($this->dependencies, fn(int $index): bool => \in_array($index + 1, $asked, true) || $index >= $this->asked, \ARRAY_FILTER_USE_KEY)),
            $this->declarations,
            $this->classes,
            $this->stated,
            $this->links,
            $this->asked,
            array_values(array_intersect($this->unknownSignatures, $asked)),
        );
    }

    private static function nameOf(SymbolPath $path): string
    {
        return ltrim($path->namespace . '\\' . $path->type, '\\');
    }
}
