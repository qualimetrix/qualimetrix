<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationRead;

/** Match graph reads in order, and project just the union with exact reference requests. */
final readonly class RequiredAnswers
{
    public function __construct(private InstallBudget $budget) {}

    /**
     * @param list<bool|DeclarationRead> $events
     * @param list<array{string, ?string}> $questions
     * @param list<bool|string> $demands
     *
     * @return array<string, InstallAnswer>|null
     */
    public function collect(array $events, array $questions, array $demands): ?array
    {
        $this->budget->require(\count($questions) + \count($demands), 0);
        $required = $this->requested($demands);
        $answers = [];
        $index = 0;
        foreach ($events as $event) {
            if (!$event instanceof DeclarationRead) {
                continue;
            }
            $name = $event->request;
            if ($event->graph && !$this->matches($event, $questions, $index++)) {
                return null;
            }
            if ($event->graph || isset($required[$name])) {
                $required[$name] = true;
                $answers[$name] ??= new InstallAnswer($event->answer, $event->path, $event->length, $event->digest);
            }
        }

        return [$index, \count($answers)] === [\count($questions), \count($required)] ? $answers : null;
    }

    /**
     * @param list<bool|string> $demands
     *
     * @return array<string, true>
     */
    private function requested(array $demands): array
    {
        $required = [];
        foreach ($demands as $request) {
            if (\is_string($request)) {
                $required[$request] = true;
            }
        }

        return $required;
    }

    /** @param list<array{string, ?string}> $questions */
    private function matches(DeclarationRead $event, array $questions, int $index): bool
    {
        return ($questions[$index] ?? null) === [$event->request, $event->answer->declaredSpelling];
    }
}
