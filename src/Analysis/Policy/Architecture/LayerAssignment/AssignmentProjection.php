<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use OutOfBoundsException;
use UnexpectedValueException;

trait AssignmentProjection
{
    public function observedNames(): array
    {
        return array_keys($this->contexts);
    }

    public function viewNames(): array
    {
        return array_keys($this->views);
    }

    public function entryCriteria(): array
    {
        return $this->entries->criteria;
    }

    public function entryOutcomes(): array
    {
        return $this->entries->outcomes;
    }

    public function maxReachWork(): int
    {
        return $this->entries->maxReachWork;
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

    public function explain(string $observedName, string $viewName, int $layerIndex): array
    {
        $layer = $this->view($viewName)->layers[$layerIndex] ?? throw new OutOfBoundsException('Unknown layer.');
        $context = $this->contexts[$observedName] ?? throw new OutOfBoundsException('Unknown observed spelling.');

        return AssignmentPatterns::evaluate(static fn(): array => AssignmentAnswers::explanation(new LayerExplanation($layer, $context)))
            ?? throw new UnexpectedValueException('Invalid layer explanation.');
    }

    public function exposed(string $observedName, string $viewName, int $layerIndex): bool
    {
        $layer = $this->view($viewName)->layers[$layerIndex] ?? throw new OutOfBoundsException('Unknown layer.');
        $context = $this->contexts[$observedName] ?? throw new OutOfBoundsException('Unknown observed spelling.');

        return AssignmentPatterns::evaluate(static fn(): bool => $layer->exposesClass($context->fqn))
            ?? throw new UnexpectedValueException('Invalid layer exposure.');
    }
}
