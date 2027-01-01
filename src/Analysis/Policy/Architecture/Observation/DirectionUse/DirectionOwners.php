<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewPlacement;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * A singleton must survive both ordinary assignment and independent placement.
 * Null denotes an unbounded set; the empty string represents no assigned layer.
 *
 * @phpstan-type Owners array<string, true>|null
 */
final class DirectionOwners
{
    /** @var array<string, Owners> */
    private array $cache = [];
    /** @var Closure(SymbolPath):(list<string|null>|string) */
    private readonly Closure $resolve;
    private readonly int $layers;
    public readonly ConsumerScope $scope;
    private readonly bool $certainExpansion;

    public function __construct(
        private readonly ViewDefinition $view,
        private readonly DirectionPopulation $population,
        ViewPlacement $placement,
    ) {
        $this->scope = new ConsumerScope($population, $view);
        $facts = $population->facts;
        $this->certainExpansion = $population->complete
            && $view->templates->placementClasses === null
            && $facts?->forPlacement($view->registry()->contextFactory) === null;
        [$this->resolve, $this->layers] = $placement->bind($view, $facts);
    }

    public function missing(string $name): bool
    {
        return $this->certainExpansion && !$this->scope->exists($name);
    }

    /** @return Owners */
    public function possible(SymbolPath $path): ?array
    {
        $work = $this->population->work;
        $work->path($path);
        $key = $path->toCanonical();
        if (\array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        $work->growing(\count($this->cache));
        $work->reserve(1 + $this->layers + \count($this->view->layers()), upcoming: 1024 + 128 * $this->layers);
        $registry = $this->view->registry();
        if ($registry->contextFactory->cachedPath($key) === null) {
            return $this->cache[$key] = null;
        }
        $ordinary = $registry->possibleOwners($path);
        $owners = $this->confirm($path, $ordinary);
        if (\is_string($owners)) {
            return $this->cache[$key] = null;
        }
        $set = [];
        foreach ([$ordinary, $owners] as $list) {
            foreach ($list as $layer) {
                if ($layer !== null && str_contains($layer, '{')) {
                    return $this->cache[$key] = null;
                }
                $set[$layer ?? ''] = true;
            }
        }

        return $this->cache[$key] = $set;
    }

    /**
     * @param list<string|null> $ordinary
     *
     * @return list<string|null>|string
     */
    private function confirm(SymbolPath $path, array $ordinary): array|string
    {
        if ($this->population->complete) {
            return ($this->resolve)($path);
        }
        if ($this->scope->knowsSpelling($path)) {
            return $ordinary;
        }
        $folded = strtolower($path->toString());
        // Without a verified declaration, cover every possible ASCII spelling.
        return ($this->resolve)($this->population->declared[$folded] ?? SymbolPath::fromClassFqn($folded));
    }
}
