<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use InvalidArgumentException;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeJudgement;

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

    /** @return array<string,array{entries:list<LayerDefinition|TemplateLayerDefinition>,path:string}> */
    public function expansionInputs(): array
    {
        return array_map(static fn(ViewDefinition $view): array => [
            'entries' => $view->entries(),
            'path' => $view->layersPath(),
        ], $this->byName);
    }

    /** All prepared registries share the same type index and project scope. */
    public function unmatchedTypes(ProjectScopeJudgement $scope): ?UnmatchedTypeJudgement
    {
        $views = $this->all();
        if ($views === []) {
            return null;
        }

        $types = array_merge(...array_map(static fn(ViewDefinition $view): array => $view->namedTypes(), $views));

        return $views[0]->registry()->contextFactory()->knownTypes()->unmatched($types, $scope);
    }
}
