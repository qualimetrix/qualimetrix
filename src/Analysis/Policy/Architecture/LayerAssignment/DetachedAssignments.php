<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use OutOfBoundsException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;

final readonly class DetachedAssignments extends AssignmentEvidence
{
    /**
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $edgeEnds
     * @param array<string,AssignmentView> $views
     */
    public function __construct(private array $contexts, private array $edgeEnds, private array $views) {}

    public function observedNames(): array
    {
        return array_keys($this->contexts);
    }

    /** Also available when no view requested a class context. */
    public function edgeEndOnly(string $name): bool
    {
        return isset($this->edgeEnds[$name]);
    }

    public function viewNames(): array
    {
        return array_keys($this->views);
    }

    public function equivalentTo(AssignmentEvidence $other): bool
    {
        if (!$other instanceof self || $this->edgeEnds !== $other->edgeEnds
            || $this->observedNames() !== $other->observedNames() || $this->viewNames() !== $other->viewNames()) {
            return false;
        }
        foreach ($this->views as $name => $view) {
            if (!$view->equivalentTo($other->views[$name])) {
                return false;
            }
        }
        foreach ($this->contexts as $name => $context) {
            if ((array) $context !== (array) $other->contexts[$name]) {
                return false;
            }
        }

        return true;
    }

    private function view(string $name): AssignmentView
    {
        return $this->views[$name] ?? throw new OutOfBoundsException('Unknown view.');
    }

    public function metadata(string $viewName): array
    {
        return $this->view($viewName)->metadata;
    }

    public function policy(string $viewName): array
    {
        return $this->view($viewName)->policy;
    }

    public function definitions(string $viewName): array
    {
        return $this->view($viewName)->definitions();
    }

    public function context(string $observedName): ?array
    {
        if (!\array_key_exists($observedName, $this->contexts)) {
            throw new OutOfBoundsException('Unknown observed spelling.');
        }
        $context = $this->contexts[$observedName];

        return $context === null ? null : ['edgeEndOnly' => isset($this->edgeEnds[$observedName])] + get_object_vars($context);
    }

    public function assignments(): iterable
    {
        foreach ($this->contexts as $name => $context) {
            if ($context === null) {
                continue;
            }
            foreach ($this->views as $viewName => $view) {
                yield [
                    'observedName' => $name,
                    'viewName' => $viewName,
                    'edgeEndOnly' => isset($this->edgeEnds[$name]),
                ] + AssignmentAnswers::row($view, $context);
            }
        }
    }

    /**
     * Exhaust every row and every alternative before the first read can escape.
     *
     * @param (Closure(array<string,mixed>):void)|null $checkRow
     */
    public function validate(?Closure $checkRow = null): void
    {
        foreach ($this->assignments() as $row) {
            $checkRow?->__invoke($row);
            foreach ($this->views[$row['viewName']]->layers as $index => $layer) {
                $this->explain($row['observedName'], $row['viewName'], $index);
            }
        }
    }

    public function explain(string $observedName, string $viewName, int $layerIndex): array
    {
        $layer = $this->view($viewName)->layers[$layerIndex] ?? throw new OutOfBoundsException('Unknown layer.');
        $context = $this->contexts[$observedName] ?? throw new OutOfBoundsException('Unknown observed spelling.');

        return AssignmentAnswers::explanation(new LayerExplanation($layer, $context));
    }
}
