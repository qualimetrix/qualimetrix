<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Binds the same configured views for live judgement and independent replay. */
final readonly class AssignmentBinding
{
    /** @param array<string,true> $provisional */
    private function __construct(
        public ViewBinding $binding,
        public ?ViewSet $accepted,
        public array $provisional,
        public ?LayerAssignmentProjection $projection,
    ) {}

    /** @param array<string,true> $provisional */
    public static function forReference(ViewSet $configured, ?ViewSet $accepted = null, array $provisional = []): self
    {
        return new self(new ViewBinding($configured), $accepted, $provisional, null);
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     */
    public static function prepare(ViewSet $configured, DependencyGraphInterface $graph, iterable $classUniverse, ?ExternalSupertypeSourceInterface $source): self
    {
        $binding = new ViewBinding($configured);
        [$classes, $views, $provisional] = $binding->bind($graph, $classUniverse, $source);

        return new self($binding, $views, $provisional, new LayerAssignmentProjection($views, $classes));
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     * @param iterable<SymbolPath> $metricClasses
     */
    public function reference(
        DependencyGraphInterface $graph,
        iterable $classUniverse,
        ?ExternalSupertypeSourceInterface $source,
        ?ProjectScopeJudgement $unmatchedTypeScope,
        iterable $metricClasses,
        ?AssignmentWork $work = null,
    ): AssignmentReference {
        [$classes, $views, $provisional] = $this->binding->bindForAssignments(
            $graph,
            $classUniverse,
            $source,
            $unmatchedTypeScope,
            $metricClasses,
            new ClassContextFactory($work),
        );

        return new AssignmentReference($classes->contextFactory, $views, $provisional);
    }

    /** @param array{prepared:bool,queried:bool,paths:list<SymbolPath>|null} $schedule */
    public function capture(
        DependencyGraphInterface $graph,
        ExternalSupertypeSourceInterface $source,
        ProjectScopeJudgement $scope,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
    ): ?DetachedAssignments {
        if (!$this->accepts($scope, $schedule)) {
            return null;
        }

        return AssignmentPatterns::evaluate(function () use ($maxEntries, $maxBytes, $schedule, $graph, $source, $scope): ?DetachedAssignments {
            $work = new AssignmentWork($maxEntries, $maxBytes);
            $paths = $schedule['paths'] ?? [];
            foreach ($paths as $path) {
                $work->path($path);
            }
            $universe = $work->universe($graph);
            $reference = $this->reference(
                $graph,
                $universe,
                $source,
                $schedule['queried'] ? $scope : null,
                $paths,
                $work,
            );

            return $reference->detach($this->accepted, $this->provisional);
        });
    }

    /** @param array{prepared:bool,queried:bool,paths:list<SymbolPath>|null} $schedule */
    private function accepts(ProjectScopeJudgement $scope, array $schedule): bool
    {
        return $schedule['prepared'] === ($this->accepted !== null)
            && DetachedAssignments::acceptsSchedule($schedule, $this->accepted?->count() ?? 0)
            && ($this->accepted === null || $this->accepted->accepts($scope, $schedule));
    }
}
