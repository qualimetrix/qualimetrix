<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

/** An independent binding. Its mutable registries never escape the reference. */
final readonly class AssignmentReference
{
    /** @param array<string, true> $provisional */
    public function __construct(
        private ClassContextFactory $contexts,
        private ViewSet $views,
        private array $provisional,
    ) {
        foreach ($views->all() as $view) {
            if (!$contexts->completedForAssignments || $view->registry()->contextFactory() !== $contexts) {
                throw new LogicException('All views must share the completed assignment binding.');
            }
        }
        if (array_diff_key($provisional, array_flip($this->viewNames())) !== []) {
            throw new LogicException('Unknown provisional view.');
        }
    }

    /** @return list<string> */
    public function observedNames(): array
    {
        return $this->contexts->observedNames();
    }

    public function context(string $observedName): ClassContext
    {
        $context = $this->contexts->cachedObserved($observedName);
        if ($context === null || !$context->graphBacked) {
            throw new LogicException('Assignment requires an already resolved class context.');
        }

        return $context;
    }

    /** @return list<string> */
    public function viewNames(): array
    {
        return array_map(static fn($view): string => $view->name(), $this->views->all());
    }

    /** @return array{hasDeclaredEntries: bool, emptyTemplates: list<string>, layers: list<string>, provisional: bool} */
    public function metadata(string $viewName): array
    {
        $view = $this->views->get($viewName);

        return [
            'hasDeclaredEntries' => !$view->isEmpty(),
            'emptyTemplates' => $view->emptyTemplateNames(),
            'layers' => $view->registry()->layerNames(),
            'provisional' => isset($this->provisional[$viewName]),
        ];
    }

    /** @return iterable<ViewAssignment> */
    public function assignments(): iterable
    {
        $views = $this->views->all();
        if ($views === []) {
            return;
        }
        foreach ($this->observedNames() as $name) {
            $this->context($name);
            foreach ($views as $view) {
                try {
                    $row = new ViewAssignment($view, $name);
                } finally {
                    $view->registry()->clearCache();
                }
                yield $row;
            }
        }
    }

    public function explain(string $observedName, string $viewName, int $layerIndex): LayerExplanation
    {
        return LayerExplanation::forLayer($this->views->get($viewName)->registry(), $layerIndex, $observedName);
    }

    public function coversResolved(ClassContextFactory $accepted): bool
    {
        if ($this->views->all() === []) {
            throw new LogicException('No assignment contexts were requested without views.');
        }

        return $this->contexts->coversResolved($accepted);
    }
}
