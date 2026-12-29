<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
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
    ) {}

    /** @param array<string,true> $provisional */
    public static function forReference(ViewSet $configured, ?ViewSet $accepted = null, array $provisional = []): self
    {
        return new self(new ViewBinding($configured), $accepted, $provisional);
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     * @param array<string, true>|null $stated see {@see ClassContextFactory}
     */
    public static function prepare(ViewSet $configured, DependencyGraphInterface $graph, iterable $classUniverse, ?ExternalSupertypeSourceInterface $source, ?array $stated = null): self
    {
        $binding = new ViewBinding($configured);
        [, $views, $provisional] = $binding->bind($graph, $classUniverse, $source, new ClassContextFactory(stated: $stated));

        return new self($binding, $views, $provisional);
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

            $digest = new AssignmentDigest();
            $facts = $reference->detach($this->accepted, $this->provisional, $digest->matches(...));
            if ($facts !== null) {
                self::admit($facts, $work, $digest);
                // Only a completed walk proves every fallible explanation succeeded.
                $digest->seal([$schedule['prepared'], $schedule['queried'], $schedule['paths']]);
            }

            return $facts;
        });
    }

    private static function admit(DetachedAssignments $facts, AssignmentWork $work, AssignmentDigest $digest): void
    {
        $rows = new AssignmentRows(new MembershipWork($work));
        foreach ($rows->metadata($facts) as $record) {
            $work->record($record);
            $digest->record($record);
        }
        $facts->validate(static function (array $row) use ($work, $digest): void {
            foreach (AssignmentAnswers::records($row) as $record) {
                $work->record($record);
                $digest->record($record);
            }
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
