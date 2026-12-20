<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison;

use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;

/** A provisional instance can change precedence for any declaration in its view. */
final readonly class Assignments
{
    /** @var array<string, ViewDefinition|null> */
    private array $views;

    /** @param array<string, true> $provisionalViews */
    public function __construct(ViewSet $views, array $provisionalViews)
    {
        $byName = [];
        foreach ($views->all() as $view) {
            $byName[$view->name()] = isset($provisionalViews[$view->name()]) ? null : $view;
        }
        $this->views = $byName;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->views);
    }

    public function owner(string $view, SymbolPath $path): string|false|null
    {
        $registry = $this->views[$view]?->registry();
        if ($registry === null || $registry->undecidedLayers($path) !== []) {
            return false;
        }

        return $registry->resolveLayer($path);
    }

    public function previousOwner(string $view, SymbolPath $path): string|false|null
    {
        $owner = $this->owner($view, $path);
        // Pairing is one-to-one. Only the head cache has subsequent readers.
        $this->views[$view]?->registry()->clearCache();

        return $owner;
    }
}
