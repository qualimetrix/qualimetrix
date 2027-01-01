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
    /** @var array<string, array<string, Owners>> Exact class components, without folding or joining them on a hit. */
    private array $cache = [];
    /** @var Closure(SymbolPath):(list<string|null>|string) */
    private readonly Closure $resolve;
    private readonly int $layers;
    public readonly ConsumerScope $scope;
    private readonly bool $certainExpansion;
    /** @var array<string,true> Includes provisional instances, which can still exist. */
    private readonly array $replayed;

    public function __construct(
        private readonly ViewDefinition $view,
        private readonly DirectionPopulation $population,
        private readonly ViewPlacement $placement,
    ) {
        $this->scope = new ConsumerScope($population, $view);
        $binding = $placement->bind($view, $population->facts);
        [$this->resolve, $this->layers] = $binding;
        $this->certainExpansion = $population->complete && !isset($binding[2]);
        $replay = $binding['replay'] ?? null;
        if ($replay !== null) {
            $population->work->reserve($this->layers, 2, 128 * $this->layers);
        }
        $this->replayed = $replay === null ? [] : array_fill_keys($replay->layerNames(), true);
    }

    public function missing(string $name): bool
    {
        return $this->certainExpansion && !$this->scope->exists($name) && !isset($this->replayed[$name]);
    }

    /** @return Owners */
    public function possible(SymbolPath $path): ?array
    {
        $work = $this->population->work;
        $work->reserve(1);
        $namespace = (string) $path->namespace;
        $type = (string) $path->type;
        if (\array_key_exists($type, $this->cache[$namespace] ?? [])) {
            return $this->cache[$namespace][$type];
        }
        $work->path($path);
        $work->growing(\count($this->cache));
        $work->growing(\count($this->cache[$namespace] ?? []));
        return $this->cache[$namespace][$type] = $this->resolveOwners($path);
    }

    /** @return Owners */
    private function resolveOwners(SymbolPath $path): ?array
    {
        $work = $this->population->work;
        $work->reserve(1 + $this->layers + \count($this->view->layers()), upcoming: 1024 + 128 * $this->layers);
        $registry = $this->view->registry();
        if ($registry->contextFactory->cachedPath($path->toCanonical()) === null) {
            return null;
        }
        $ordinary = $registry->possibleOwners($path, $this->placement->scan->layer(...));
        $owners = $this->confirm($path, $ordinary);
        if (\is_string($owners)) {
            return null;
        }
        $set = [];
        foreach ([$ordinary, $owners] as $list) {
            foreach ($list as $layer) {
                if ($layer !== null && str_contains($layer, '{')) {
                    return null;
                }
                $set[$layer ?? ''] = true;
            }
        }

        return $set;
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
