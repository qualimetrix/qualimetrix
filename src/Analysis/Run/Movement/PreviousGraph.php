<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Movement;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Core\Path\RelativePath;
use Throwable;

/** Reverse the selected delta in the final working context before graph canonicalization. */
final readonly class PreviousGraph
{
    /** @param Closure(): DeclarationTraversal $traversal */
    public function __construct(
        private DependencyGraphBuilderInterface $builder,
        private Closure $traversal,
    ) {}

    public function rebuild(
        MovementRequest $request,
        RunConfiguration $configuration,
        DiscoveredProjectFiles $discovery,
        CollectionPhaseOutput $head,
    ): PreviousGraphResult {
        if ($request->changes === null) {
            return new PreviousGraphResult(null, [], MovementStatus::unavailable('git-observation'));
        }
        if ($request->changes === []) {
            return new PreviousGraphResult(null, [], null);
        }

        $failures = new SourceFailures();
        $admission = new SourceAdmission($configuration, $head, $failures);
        $admission->check($request->changes, $discovery);
        $previous = new PreviousSources($configuration, $failures);
        $failure = $failures->status();
        if ($failure !== null) {
            return new PreviousGraphResult(null, [], $failure);
        }
        if ($admission->versions !== []) {
            $previous->read($request->source, $admission->versions, ($this->traversal)());
        }
        $failure = $failures->status();
        if ($failure !== null || ($previous->paths === [] && $admission->current === [])) {
            return new PreviousGraphResult(null, [], $failure);
        }

        return $this->replace($head, $previous, $this->origins($admission, $previous));
    }

    /** @return array<string, RelativePath|false|null> */
    private function origins(SourceAdmission $admission, PreviousSources $previous): array
    {
        $changed = [];
        foreach ($admission->current as $path => $change) {
            $old = $change->previous;
            if ($old === null) {
                $changed[$path] = $change->rename ? false : null;
                continue;
            }
            $origin = $previous->paths[$old->path->value()] ?? null;
            $changed[$path] = $origin === null ? false : ($change->rename ? $origin : null);
        }

        return $changed;
    }

    /** @param array<string, RelativePath|false|null> $changed */
    private function replace(CollectionPhaseOutput $head, PreviousSources $previous, array $changed): PreviousGraphResult
    {
        $declarations = [];
        foreach ($head->classLikeDeclarations as $fact) {
            if (!\array_key_exists($fact->declaration->file->value(), $changed)) {
                $declarations[] = $fact;
            }
        }
        $dependencies = [];
        foreach ($head->dependencies as $edge) {
            if (!\array_key_exists($edge->source->file->value(), $changed)) {
                $dependencies[] = $edge;
            }
        }
        foreach ($previous->declarations as $fact) {
            $declarations[] = $fact;
        }
        foreach ($previous->dependencies as $edge) {
            $dependencies[] = $edge;
        }
        try {
            $build = $this->builder->build($dependencies, $declarations);
        } catch (Throwable) {
            return new PreviousGraphResult(null, [], MovementStatus::unavailable('previous-graph-failed'));
        }

        return new PreviousGraphResult($build->graph, $changed, null);
    }
}
