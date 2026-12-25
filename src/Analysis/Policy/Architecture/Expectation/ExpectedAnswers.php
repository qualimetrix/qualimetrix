<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

/** Reads `expect`: one answer, or a map of views to answers. */
final readonly class ExpectedAnswers
{
    /** @param non-empty-list<string> $views */
    public function __construct(private array $views) {}

    /** @return string|non-empty-array<string, string> the answer or view => answer, placeholders and all */
    public function read(mixed $written, AnswerVocabulary $vocabulary, EntrySpot $spot): string|array
    {
        if ($written === null || \is_array($written) && array_is_list($written)) {
            throw $spot->refusal('expect', \sprintf('write an answer, or a map of views to answers: %s.', implode(', ', $vocabulary->words())));
        }
        if (!\is_array($written)) {
            return $spot->text($written, 'expect');
        }
        $expected = [];
        foreach ($written as $view => $answer) {
            if (!\in_array($view, $this->views, true)) {
                throw $spot->refusal('expect', \sprintf('there is no view "%s". Views: %s.', $view, implode(', ', $this->views)));
            }
            $expected[$view] = $spot->text($answer, 'expect.' . $view);
        }

        return $expected;
    }

    /**
     * An answer is judged as it reads once its placeholders are filled.
     *
     * @param string|array<string, string> $texts
     * @param array<string, string> $row
     *
     * @return array<string, string> view => answer; empty when no view may object
     */
    public function resolve(string|array $texts, array $row, int $classes, EntrySpot $spot): array
    {
        $vocabulary = AnswerVocabulary::forClasses($classes);
        if (\is_string($texts)) {
            return $this->everywhere(self::judged($texts, $row, 'expect', $vocabulary, $spot), $spot);
        }
        $expected = [];
        foreach ($texts as $view => $text) {
            $expected[$view] = self::judged($text, $row, 'expect.' . $view, $vocabulary, $spot);
        }

        return $expected;
    }

    /** @return array<string, string> */
    private function everywhere(string $answer, EntrySpot $spot): array
    {
        if ($answer === AnswerVocabulary::ALLOWED) {
            return [];
        }
        if (\count($this->views) === 1) {
            return [$this->views[0] => $answer];
        }

        throw $spot->refusal('expect', \sprintf(
            'the policy has several views; name the one that answers "%s", as in {%s: %s}. Views: %s.',
            $answer,
            $this->views[0],
            $answer,
            implode(', ', $this->views),
        ));
    }

    /** @param array<string, string> $row */
    private static function judged(string $text, array $row, string $key, AnswerVocabulary $vocabulary, EntrySpot $spot): string
    {
        $answer = Placeholders::fill($text, $row);
        $problem = $vocabulary->problemWith($answer);

        return $problem === null ? $answer : throw $spot->refusal($key, $problem);
    }
}
