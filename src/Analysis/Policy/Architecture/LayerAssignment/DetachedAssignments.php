<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use OutOfBoundsException;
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

final readonly class DetachedAssignments extends AssignmentEvidence
{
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

    public function verifyGraph(
        DependencyFactsInterface $graph,
        ExternalSupertypeSourceInterface $closed,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        ?Closure $checkpoint = null,
    ): void {
        [$prepared, $queried, $paths] = $schedule;
        if (!self::acceptsSchedule(compact('prepared', 'queried', 'paths'), \count($this->views))) {
            throw new UnexpectedValueException('Inconsistent assignment schedule.');
        }
        try {
            $work = AssignmentWork::forGraphVerification($maxEntries, $maxBytes, $checkpoint);
            $universe = $work->universe($graph);
            $questions = self::questions($paths, $universe, $work->path(...), $checkpoint);
            $factory = new ClassContextFactory($work);
            $factory->bindExternalSupertypeSource($closed);
            self::checkAnalysedIndex($universe, $checkpoint);
            $factory->bindGraph($graph, $universe);
            $names = $factory->observedNames();
            $work->checkMemory(32 * \count($this->contexts));
            if ($names !== $this->observedNames()) {
                throw new UnexpectedValueException('Inconsistent graph spellings.');
            }
            if (array_any($names, fn(string $name): bool => isset($this->edgeEnds[$name]) === $factory->analysed->contains($name))) {
                throw new UnexpectedValueException('Inconsistent declaration origin.');
            }
            if ($this->views === [] && $this->entryCriteria() === []) {
                $work->checkMemory();
                return;
            }
            $this->replayContexts($factory, $universe, ['queried' => $queried, 'paths' => $questions]);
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

    /**
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return iterable<array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>}>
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
                (new LayerExplanation($layer, $context))->verify();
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
