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
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\AssignmentMismatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Core\Symbol\SymbolPath;
use UnexpectedValueException;

final readonly class DetachedAssignments extends AssignmentEvidence
{
    /**
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $edgeEnds
     * @param array<string,AssignmentView> $views
     */
    public function __construct(private array $contexts, private array $edgeEnds, private array $views, private EntryAssignments $entries) {}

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
    ): void {
        [$prepared, $queried, $paths] = $schedule;
        if (!self::acceptsSchedule(compact('prepared', 'queried', 'paths'), \count($this->views))) {
            throw new UnexpectedValueException('Inconsistent assignment schedule.');
        }
        try {
            $work = new AssignmentWork($maxEntries, $maxBytes);
            $universe = $work->universe($graph);
            $questions = self::questions($paths, $universe, $work->path(...));
            $factory = new ClassContextFactory($work);
            $factory->bindExternalSupertypeSource($closed);
            $factory->bindGraph($graph, $universe);
            $this->checkNames($factory);
            if ($this->views !== []) {
                $this->replayViews($factory, $universe, $queried, $questions, $work);
            } elseif ($this->entryCriteria() !== []) {
                ViewBinding::completeEntries($factory);
            } else {
                return;
            }
            foreach ($this->contexts as $name => $context) {
                if ((array) $factory->cachedObserved($name) !== (array) $context) {
                    throw new UnexpectedValueException('Inconsistent graph context.');
                }
            }
        } catch (AssignmentLimit|AssignmentMismatch|ExternalAnswerUnavailable $error) {
            throw new UnexpectedValueException('Assignment replay failed.', previous: $error);
        }
    }

    /**
     * @param list<SymbolPath> $universe
     * @param list<SymbolPath> $questions
     */
    private function replayViews(ClassContextFactory $factory, array $universe, bool $queried, array $questions, AssignmentWork $work): void
    {
        // The first template visits every declaration before the unmatched-type query.
        if ($this->hasTemplates()) {
            foreach ($universe as $path) {
                $factory->build($path);
            }
        }
        if ($queried) {
            $factory->knownTypes()->among($this->typeQuestions($work));
        }
        $factory->completeObserved($questions);
    }

    private function checkNames(ClassContextFactory $factory): void
    {
        if ($factory->observedNames() !== $this->observedNames()) {
            throw new UnexpectedValueException('Inconsistent graph spellings.');
        }
        foreach ($this->contexts as $name => $_) {
            if ($this->edgeEndOnly($name) === $factory->analysed->contains($name)) {
                throw new UnexpectedValueException('Inconsistent declaration origin.');
            }
        }
    }

    /** @return list<string> */
    private function typeQuestions(AssignmentWork $work): array
    {
        $names = [];
        foreach ($this->namedTypes() as $name) {
            $work->bytes(\strlen($name));
            $names[$name] = true;
        }

        return array_keys($names);
    }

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

    public function equivalentTo(AssignmentEvidence $other): bool
    {
        if (!$other instanceof self || (array) $this->entries !== (array) $other->entries || $this->edgeEnds !== $other->edgeEnds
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
