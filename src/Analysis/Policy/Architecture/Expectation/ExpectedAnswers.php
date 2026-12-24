<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

/** Reads `expect`: one answer, or a map of views to answers. */
final readonly class ExpectedAnswers
{
    /** @param non-empty-list<string> $views */
    public function __construct(private array $views) {}

    /** @return array<string, string> view => answer; empty when no view may object */
    public function read(mixed $written, AnswerVocabulary $vocabulary, EntrySpot $spot): array
    {
        if ($written === null || \is_array($written) && array_is_list($written)) {
            throw $spot->refusal('expect', \sprintf('write an answer, or a map of views to answers: %s.', implode(', ', $vocabulary->words())));
        }

        return \is_array($written) ? $this->byView($written, $vocabulary, $spot) : $this->everywhere(self::answer($written, 'expect', $vocabulary, $spot), $spot);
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

    /**
     * @param array<array-key, mixed> $written
     *
     * @return array<string, string>
     */
    private function byView(array $written, AnswerVocabulary $vocabulary, EntrySpot $spot): array
    {
        $expected = [];
        foreach ($written as $view => $answer) {
            if (!\in_array($view, $this->views, true)) {
                throw $spot->refusal('expect', \sprintf('there is no view "%s". Views: %s.', $view, implode(', ', $this->views)));
            }
            $expected[$view] = self::answer($answer, 'expect.' . $view, $vocabulary, $spot);
        }

        return $expected;
    }

    private static function answer(mixed $written, string $key, AnswerVocabulary $vocabulary, EntrySpot $spot): string
    {
        $answer = $spot->text($written, $key);
        $problem = $vocabulary->problemWith($answer);

        return $problem === null ? $answer : throw $spot->refusal($key, $problem);
    }
}
