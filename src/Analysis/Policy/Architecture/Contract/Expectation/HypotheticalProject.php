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
     * @param list<string> $unstated declared classes whose parents, interfaces and attributes nobody stated
     * @param list<string> $links the dependencies in words, the asked ones first
     * @param int $asked how many of the links are asked about, by one case or by several that share the project
     */
    public function __construct(
        public array $dependencies,
        public array $declarations,
        public array $classes,
        public array $unstated,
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

    /**
     * The classes to state facts about before anything can be said of this one.
     *
     * @return list<string>
     */
    public function unstatedBehind(string $class): array
    {
        if (\in_array($class, $this->unstated, true)) {
            return [$class];
        }
        $named = [];
        foreach ($this->dependencies as $dependency) {
            if ($dependency->sourceLogical()->toString() === $class) {
                $named[] = $dependency->targetLogical()->toString();
            }
        }
        $direct = array_values(array_intersect($this->unstated, $named));

        return $direct === [] ? $this->unstated : $direct;
    }

    public function declares(string $class): bool
    {
        return array_any($this->universe(), static fn(SymbolPath $path): bool => $path->toString() === $class);
    }
}
