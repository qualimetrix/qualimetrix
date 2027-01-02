<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\KnownTypes;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Core\Symbol\SymbolPath;
use UnexpectedValueException;

/** @phpstan-import-type AssignmentRow from \Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead */
final readonly class DetachedAssignments extends AssignmentEvidence
{
    use AssignmentProjection;

    /**
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $edgeEnds
     * @param array<string,AssignmentView> $views
     * @param (Closure(string):bool)|null $admission Capture-only comparison, never restored.
     */
    public function __construct(
        private array $contexts,
        public array $edgeEnds,
        private array $views,
        private EntryAssignments $entries,
        private ?Closure $admission = null,
    ) {}

    public function admits(string $candidate): bool
    {
        return $this->admission?->__invoke($candidate) === true;
    }

    /** @param array{prepared:bool,queried:bool,paths:list<string|SymbolPath>|null} $schedule */
    public static function acceptsSchedule(array $schedule, int $views): bool
    {
        if (!$schedule['prepared']) {
            return [$schedule['queried'], $schedule['paths']] === [false, null];
        }

        return ($schedule['paths'] === null) === ($views === 0);
    }

    /**
     * @param array{bool,bool,list<string>|null} $schedule
     * @param list<string> $observed
     * @param array<string,true> $ends
     *
     * @return array{ClassContextFactory,list<SymbolPath>,list<SymbolPath>}
     */
    public static function bindUniverse(
        DependencyFactsInterface $graph,
        array $schedule,
        int $views,
        array $observed,
        array $ends,
        AssignmentWork $work,
        ?ExternalSupertypeSourceInterface $closed = null,
    ): array {
        [$prepared, $queried, $paths] = $schedule;
        if (!self::acceptsSchedule(compact('prepared', 'queried', 'paths'), $views)) {
            throw new UnexpectedValueException('Inconsistent assignment schedule.');
        }
        $checkpoint = $work->checkpoint;
        $universe = $work->universe($graph);
        $questions = self::questions($paths, $universe, $work->path(...), $checkpoint);
        $factory = new ClassContextFactory($work);
        $factory->bindExternalSupertypeSource($closed);
        self::checkAnalysedIndex($universe, $checkpoint);
        $factory->bindGraph($graph, $universe);
        $names = $factory->observedNames();
        if ($names !== $observed) {
            throw new UnexpectedValueException('Inconsistent graph spellings.');
        }
        if (array_any($names, static fn(string $name): bool => isset($ends[$name]) === $factory->analysed->contains($name))) {
            throw new UnexpectedValueException('Inconsistent declaration origin.');
        }

        return [$factory, $universe, $questions];
    }

    public function verifyGraph(
        DependencyFactsInterface $graph,
        ExternalSupertypeSourceInterface $closed,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        ?Closure $checkpoint = null,
    ): void {
        try {
            $work = AssignmentWork::forGraphVerification($maxEntries, $maxBytes, $checkpoint);
            $work->checkMemory(32 * \count($this->contexts));
            [$factory, $universe, $questions] = self::bindUniverse(
                $graph,
                $schedule,
                \count($this->views),
                $this->observedNames(),
                $this->edgeEnds,
                $work,
                $closed,
            );
            if ($this->views === [] && $this->entryCriteria() === []) {
                $work->checkMemory();
                return;
            }
            $this->replayContexts($factory, $universe, ['queried' => $schedule[1], 'paths' => $questions]);
            foreach ($this->contexts as $name => $context) {
                $work->checkMemory();
                if ((array) $factory->cachedObserved($name) !== (array) $context) {
                    throw new UnexpectedValueException('Inconsistent graph context.');
                }
            }
            $work->checkMemory();
        } catch (AssignmentLimit|ExternalAnswerUnavailable $error) {
            throw new UnexpectedValueException('Assignment replay failed.', previous: $error);
        }
    }

    /**
     * @param list<SymbolPath> $universe
     * @param array{queried:bool,paths:list<SymbolPath>} $schedule
     */
    private function replayContexts(ClassContextFactory $factory, array $universe, array $schedule): void
    {
        if ($this->views === []) {
            ViewBinding::completeEntries($factory);

            return;
        }
        // The first template visits every declaration before the unmatched-type query.
        if ($this->hasTemplates()) {
            foreach ($universe as $path) {
                $factory->build($path);
            }
        }
        if ($schedule['queried']) {
            $work = $factory->work;
            \assert($work !== null);
            $names = [];
            foreach ($this->namedTypes() as $name) {
                $work->bytes(\strlen($name));
                $work->growing(\count($names));
                $names[$name] = true;
            }
            $work->checkMemory(32 * \count($names));
            KnownTypes::fromContext($factory)->among(array_keys($names));
        }
        $factory->completeObserved($schedule['paths']);
    }

    /** @param (Closure(int):void)|null $checkpoint */
    public function equivalentTo(AssignmentEvidence $other, ?Closure $checkpoint = null): bool
    {
        if (!$other instanceof self) {
            return false;
        }
        $checkpoint?->__invoke(32 * (\count($this->contexts) + \count($other->contexts) + \count($this->views) + \count($other->views)));
        if ([(array) $this->entries, $this->edgeEnds, $this->observedNames(), $this->viewNames()]
            !== [(array) $other->entries, $other->edgeEnds, $other->observedNames(), $other->viewNames()]) {
            return false;
        }

        return array_all($this->views, static fn(AssignmentView $view, string $name): bool => $view->equivalentTo($other->views[$name], $checkpoint))
            && array_all($this->contexts, static fn(?ClassContext $context, string $name): bool => (array) $context === (array) $other->contexts[$name]);
    }

    /**
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return iterable<AssignmentRow>
     */
    public function assignments(?Closure $checkpoint = null): iterable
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
                ] + AssignmentAnswers::row($view, $context, $checkpoint);
            }
        }
    }

    /**
     * Exhaust every row, and every alternative whose regex can still fail,
     * before the first read can escape.
     *
     * @param (Closure(array<string,mixed>):void)|null $checkRow
     * @param (Closure(int):void)|null $checkpoint
     */
    public function validate(?Closure $checkRow = null, ?Closure $checkpoint = null): void
    {
        $fallible = AssignmentView::fallibleLayers($this->views, $checkpoint);
        foreach ($this->assignments($checkpoint) as $row) {
            $checkRow?->__invoke($row);
            $context = $this->contexts[$row['observedName']];
            \assert($context !== null);
            foreach ($fallible[$row['viewName']] as $layer) {
                LayerExplanation::verify($layer, $context);
            }
        }
    }
}
