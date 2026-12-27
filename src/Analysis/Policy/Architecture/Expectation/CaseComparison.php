<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Mismatch;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Objection;

/** Compares what the policy answered about one case with what its author expects. */
final readonly class CaseComparison
{
    private const string UNDECIDED = 'undecided';
    private const string NO_OBJECTION = 'no objection';

    private AnswerVocabulary $vocabulary;

    /**
     * @param list<Objection> $objections
     * @param array<string, array<string, LayerAnswer>> $layers view => class => answer
     */
    public function __construct(
        private ExpectationCase $case,
        private array $objections,
        private array $layers,
    ) {
        $this->vocabulary = AnswerVocabulary::forClasses(\count($case->classes));
    }

    /** @return list<Mismatch> */
    public function mismatches(): array
    {
        $mismatches = [];
        foreach ($this->layers as $view => $layers) {
            $mismatch = $this->answerIn($view, $layers);
            if ($mismatch !== null) {
                $mismatches[] = $mismatch;
            }
            array_push($mismatches, ...$this->strayObjections($view, $layers));
        }

        return $mismatches === [] ? $this->unknownEnds() : $mismatches;
    }

    /** @param array<string, LayerAnswer> $layers */
    private function answerIn(string $view, array $layers): ?Mismatch
    {
        $expected = $this->case->expected[$view] ?? null;
        $open = array_filter($layers, static fn(LayerAnswer $answer): bool => $answer->isOpen());
        if ($open !== []) {
            return $this->mismatch($view, $expected, self::UNDECIDED, $layers, self::openNote($open), about: array_keys($open));
        }
        $answering = $this->answering($view, $layers);
        if (array_any($answering, fn(Objection $objection): bool => $this->case->dependsOnSignature($objection, $layers))) {
            return $this->mismatch($view, $expected, self::UNDECIDED, $layers, 'State the native kind and set "signature" to true for a visible signature or false for a private use.');
        }
        $holds = $answering === [] ? $this->holdsInSilence($expected, $layers) : $this->isMetBy($expected, $answering);
        if ($holds) {
            return null;
        }

        return $this->mismatch(
            $view,
            $expected,
            $answering === []
                ? $this->silentAnswer($layers)
                : implode(', ', array_unique(array_map(static fn(Objection $objection): string => $objection->answer(), $answering))),
            $layers,
            objections: $answering,
        );
    }

    /** @param array<string, LayerAnswer> $layers */
    private function holdsInSilence(?string $expected, array $layers): bool
    {
        return $expected === null || $expected === $this->silentAnswer($layers);
    }

    /** @param non-empty-list<Objection> $answering */
    private function isMetBy(?string $expected, array $answering): bool
    {
        // "Unassigned" states a fact about layers; whether a rule minds is another question.
        if ($this->vocabulary === AnswerVocabulary::OneClass && $expected === AnswerVocabulary::UNASSIGNED) {
            return true;
        }

        return array_all($answering, static fn(Objection $objection): bool => $objection->harmless === null && $objection->rule === $expected);
    }

    /** @param array<string, LayerAnswer> $layers */
    private function silentAnswer(array $layers): string
    {
        $classes = $this->case->classes;
        if ($this->vocabulary === AnswerVocabulary::OneClass) {
            return $layers[$classes[0]]->layer ?? AnswerVocabulary::UNASSIGNED;
        }

        return $layers[$classes[0]]->layer === null || $layers[$classes[\count($classes) - 1]]->layer === null
            ? AnswerVocabulary::UNASSIGNED
            : AnswerVocabulary::ALLOWED;
    }

    /**
     * @param array<string, LayerAnswer> $layers
     *
     * @return list<Objection>
     */
    private function answering(string $view, array $layers): array
    {
        return array_values(array_filter($this->objections, fn(Objection $objection): bool => $objection->view === $view
            && \in_array($objection->rule, $this->vocabulary->rules(), true)
            && ($objection->rule === ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME
                ? $layers[$this->case->classes[0]]->layer === null
                : $this->isAsked($objection))));
    }

    private function isAsked(Objection $objection): bool
    {
        return array_diff($objection->links, $this->case->asked) === [];
    }

    /** Another kind of the same dependency, judged in the same project and compared by its own case. */
    private function isAskedElsewhere(Objection $objection): bool
    {
        return !$this->isAsked($objection)
            && array_all($objection->links, fn(int $link): bool => $link <= $this->case->project->asked);
    }

    /**
     * Objections to the stated facts, and direct refusals of a route's step.
     *
     * @param array<string, LayerAnswer> $layers
     *
     * @return list<Mismatch>
     */
    private function strayObjections(string $view, array $layers): array
    {
        $mismatches = [];
        foreach ($this->objections as $objection) {
            if ($objection->view !== $view || $objection->rule === ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME || $this->isAskedElsewhere($objection)) {
                continue;
            }
            if ($this->isAsked($objection) && \in_array($objection->rule, $this->vocabulary->rules(), true)) {
                continue;
            }
            $links = array_map(fn(int $link): string => $this->case->project->links[$link - 1], $objection->links);
            if ($this->case->dependsOnSignature($objection, $layers)) {
                $mismatches[] = $this->mismatch($view, self::NO_OBJECTION . ' to ' . implode(', ', $links), self::UNDECIDED, $layers, 'Test this step as a pair with an explicit native kind and "signature".');
                continue;
            }
            $mismatches[] = $this->mismatch(
                $view,
                self::NO_OBJECTION . ' to ' . implode(', ', $links),
                $objection->answer(),
                $layers,
                $this->isAsked($objection)
                    ? 'A step of a route has to be permitted by itself. Expect a direct refusal in an entry about the two classes.'
                    : 'The entry states this link as a fact, or a route runs through it.',
                [$objection],
            );
        }

        return $mismatches;
    }

    /**
     * A misspelled class has no layer anywhere, and nothing objects to it.
     *
     * @return list<Mismatch>
     */
    private function unknownEnds(): array
    {
        if ($this->vocabulary === AnswerVocabulary::OneClass || \in_array(AnswerVocabulary::UNASSIGNED, $this->case->expected, true)) {
            return [];
        }
        $mismatches = [];
        foreach ([$this->case->classes[0], $this->case->classes[\count($this->case->classes) - 1]] as $class) {
            if (!array_any($this->layers, static fn(array $layers): bool => $layers[$class]->layer !== null)) {
                $mismatches[] = new Mismatch(null, \sprintf('a layer for %s', $class), AnswerVocabulary::UNASSIGNED, note: 'No view assigns this class, so no view judged the dependency.');
            }
        }

        return $mismatches;
    }

    /** @param non-empty-array<string, LayerAnswer> $open */
    private static function openNote(array $open): string
    {
        $unstated = $unread = [];
        foreach ($open as $answer) {
            $unstated += array_flip($answer->unstated);
            $unread += array_flip($answer->unread);
        }

        return implode(' ', array_filter([
            \sprintf('The layer of %s depends on facts nobody states.', implode(', ', array_keys($open))),
            $unstated === [] ? '' : \sprintf("Add given: {'%s': {...}}, or {} for a class without such facts.", implode("': {...}, '", array_keys($unstated))),
            $unread === [] ? '' : \sprintf('Install the package of %s below "vendor": its declaration was not found there.', implode(', ', array_keys($unread))),
        ]));
    }

    /**
     * @param array<string, LayerAnswer> $layers
     * @param list<Objection> $objections
     * @param list<string> $about classes to show beside the asked ones
     */
    private function mismatch(string $view, ?string $expected, string $actual, array $layers, ?string $note = null, array $objections = [], array $about = []): Mismatch
    {
        return new Mismatch(
            $view,
            $expected ?? self::NO_OBJECTION,
            $actual,
            array_map(static fn(LayerAnswer $answer): string => $answer->describe(), array_intersect_key($layers, array_flip([...$this->case->classes, ...$about]))),
            $note,
            array_values(array_unique(array_map(static fn(Objection $objection): string => $objection->message, $objections))),
        );
    }
}
