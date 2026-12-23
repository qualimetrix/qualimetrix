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

    /** @param array<string,true> $provisional */
    public function detach(?ViewSet $accepted, array $provisional): ?DetachedAssignments
    {
        $work = $this->contexts->work ?? throw new LogicException('Only a bounded reference can be detached.');
        // Even an empty project has a count header in the assignment stream.
        $work->reserve(1);
        $work->bytes(\strlen('assignments'));
        $names = $this->observedNames();
        $work->reserve(\count($names), 2);
        $views = [];
        foreach ($this->views->all() as $view) {
            $views[$view->name()] = new AssignmentView($view, $this->provisional, $work, \count($names), recordPasses: 1);
        }
        if ($accepted !== null && !$this->agrees($accepted, $provisional, $views)) {
            return null;
        }

        [$contexts, $ends] = $this->observations($names);
        $entries = AssignmentView::entryPoints($this->views->entryPoints, $contexts, $ends, $this->views->maxReachWork, $work, recordPasses: 1);
        $result = new DetachedAssignments($contexts, $ends, $views, $entries);
        $result->validate();

        return $result;
    }

    /**
     * @param list<string> $names
     *
     * @return array{array<string,ClassContext|null>,array<string,true>}
     */
    private function observations(array $names): array
    {
        $views = $this->views->count();
        $work = $this->contexts->work ?? throw new LogicException('Observation requires a bounded binding.');
        $contexts = [];
        $ends = [];
        foreach ($names as $name) {
            $declared = $this->contexts->analysed->contains($name);
            if (!$declared) {
                $ends[$name] = true;
            } elseif ($this->views->entryPoints !== []) {
                $work->bytes(\strlen($name)); // The entryClass record repeats the observed spelling.
            }
            $context = $views > 0 || ($declared && $this->views->entryPoints !== []) ? $this->context($name) : null;
            if ($context !== null) {
                $cuts = $context->ancestryCuts;
                $work->reserve(\count($cuts['parentChain']) + \count($cuts['interfaces']), $views);
            }
            $contexts[$name] = $context;
        }

        return [$contexts, $ends];
    }

    /**
     * @param array<string,true> $provisional
     * @param array<string,AssignmentView> $views
     */
    private function agrees(ViewSet $accepted, array $provisional, array $views): bool
    {
        $work = $this->contexts->work;
        \assert($work !== null);
        if ([$provisional, $accepted->count(), $accepted->maxReachWork, $accepted->entryPoints]
            !== [$this->provisional, \count($views), $this->views->maxReachWork, $this->views->entryPoints]) {
            return false;
        }
        if ($views === []) {
            return $this->views->entryPoints === [] || $this->agreesOnDeclarations($accepted->classes?->contextFactory);
        }
        $names = array_keys($views);
        foreach ($accepted->all() as $index => $view) {
            if ($names[$index] !== $view->name() || \count($view->layers()) !== \count($views[$view->name()]->layers)) {
                return false;
            }
            $live = new AssignmentView($view, $provisional, $work, 0);
            if (!$views[$view->name()]->equivalentTo($live)) {
                return false;
            }
        }

        return $this->coversResolved($accepted->all()[0]->registry()->contextFactory());
    }

    private function agreesOnDeclarations(?ClassContextFactory $accepted): bool
    {
        if ($accepted === null || $accepted->observedNames() !== $this->observedNames()) {
            return false;
        }
        foreach ($this->observedNames() as $name) {
            if ($accepted->analysed->contains($name) !== $this->contexts->analysed->contains($name)) {
                return false;
            }
            $this->contexts->work?->observedKey($name);
            $live = $accepted->cachedObserved($name);
            if ($live !== null && (array) $live !== (array) $this->contexts->cachedObserved($name)) {
                return false;
            }
        }

        return true;
    }
}
