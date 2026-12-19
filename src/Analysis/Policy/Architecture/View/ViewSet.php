<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use InvalidArgumentException;

/** Ordered partitions of the same declaration universe. */
final readonly class ViewSet
{
    public const int DEFAULT_MAX_EXPANDED_LAYERS = 500;

    /** @var array<string, ViewDefinition> */
    private array $byName;

    /** @param list<ViewDefinition> $views */
    public function __construct(array $views, public int $maxExpandedLayers = self::DEFAULT_MAX_EXPANDED_LAYERS)
    {
        $byName = [];
        foreach ($views as $view) {
            if (isset($byName[$view->name()])) {
                throw new InvalidArgumentException('Duplicate architecture view: ' . $view->name());
            }
            $byName[$view->name()] = $view;
        }
        $this->byName = $byName;
    }

    /** @return list<ViewDefinition> */
    public function all(): array
    {
        return array_values($this->byName);
    }

    public function get(string $name): ViewDefinition
    {
        return $this->byName[$name] ?? throw new InvalidArgumentException('Unknown architecture view: ' . $name);
    }
}
