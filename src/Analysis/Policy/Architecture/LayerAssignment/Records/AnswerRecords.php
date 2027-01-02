<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentAnswers;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use UnexpectedValueException;

/**
 * Check relations within one sparse answer without testing membership.
 *
 * @phpstan-import-type AssignmentAnswer from \Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead
 * @phpstan-import-type AssignmentMatch from \Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead
 */
final readonly class AnswerRecords
{
    /** @var array<string,int> */
    private array $positions;

    public function __construct(private AssignmentInput $input, private AssignmentView $view)
    {
        $input->work->checkMemory(80 * \count($view->layers));
        $this->positions = array_flip($view->metadata['layers']);
    }

    /** @return AssignmentAnswer */
    public function read(ContextRecords $context): array
    {
        $matches = $this->matches('matches');
        $established = $this->matches('established');
        $this->input->work->checkMemory(256 * (\count($matches) + \count($established)));
        $shadowVerdicts = $this->shadows(array_keys($established));
        $excluded = $this->names('excluded');
        $undecided = $this->names('undecided');
        $unansweredExcludes = $this->names('unansweredExcludes');
        $this->checkMatches($matches, $established, $unansweredExcludes, $excluded);
        $this->checkDoubt($context, $undecided, $unansweredExcludes);
        $contenders = $this->contenders($undecided, $unansweredExcludes, array_key_first($established), $excluded);
        $chainStopsAt = $undecided === [] ? [] : $context->chainStops($this->input);

        return [
            'matches' => array_values($matches),
            'established' => array_values($established),
            'shadowVerdicts' => $shadowVerdicts,
        ] + compact('excluded', 'undecided', 'unansweredExcludes', 'contenders', 'chainStopsAt');
    }

    /**
     * @param list<string> $undecided
     * @param list<string> $unanswered
     */
    private function checkDoubt(ContextRecords $context, array $undecided, array $unanswered): void
    {
        if ($undecided === [] && $unanswered === []) {
            return;
        }
        $this->input->work->checkMemory(80 * \count($unanswered));
        $negative = array_flip($unanswered);
        foreach ($unanswered as $name) {
            $spec = $this->view->layers[$this->positions[$name]]->membership->exclude;
            AssignmentInput::same($spec !== null && AssignmentAnswers::hasUnknown($context->context, $spec), true);
        }
        foreach ($undecided as $name) {
            if (!isset($negative[$name])) {
                AssignmentInput::same(AssignmentAnswers::hasUnknown($context->context, $this->view->layers[$this->positions[$name]]->membership), true);
            }
        }
    }

    private function position(string $name, int $previous): int
    {
        $index = $this->positions[$name] ?? throw new UnexpectedValueException('Unknown assignment layer.');
        AssignmentInput::same($index > $previous, true);

        return $index;
    }

    /** @return list<string> */
    private function names(string $tag): array
    {
        $names = [];
        $index = -1;
        while ($this->input->at($tag)) {
            $name = $this->input->text($this->input->read($tag, 1)[1]);
            $index = $this->position($name, $index);
            $this->input->work->appending(\count($names));
            $names[] = $name;
        }

        return $names;
    }

    /** @return array<string,AssignmentMatch> */
    private function matches(string $tag): array
    {
        $result = [];
        $index = -1;
        while ($this->input->at($tag)) {
            [, $name, $storedOwnership] = $this->input->read($tag, 2);
            $layerName = $this->input->text($name);
            $index = $this->position($layerName, $index);
            $spec = $this->view->layers[$index]->membership;
            $ownsItsPatterns = $spec->ownsItsPatterns();
            AssignmentInput::same($storedOwnership, $ownsItsPatterns);
            $matchedCriteria = MembershipRecords::matched($this->input, $spec);
            $this->input->work->growing(\count($result));
            $result[$layerName] = compact('layerName', 'matchedCriteria', 'ownsItsPatterns');
        }

        return $result;
    }

    /**
     * @param list<string> $established
     *
     * @return list<array{earlier:string,later:string,exemption:string|null}>
     */
    private function shadows(array $established): array
    {
        $shadows = [];
        $earlier = array_shift($established);
        if ($earlier === null) {
            return [];
        }
        foreach ($established as $later) {
            [, $first, $second, $exemption] = $this->input->read('shadow', 3);
            AssignmentInput::same([$first, $second], [$earlier, $later]);
            if ($exemption !== null) {
                $exemption = $this->input->text($exemption);
                AssignmentInput::same(AssignmentAnswers::validExemption($exemption), true);
            }
            $this->input->work->appending(\count($shadows));
            $shadows[] = compact('earlier', 'later', 'exemption');
        }

        return $shadows;
    }

    /**
     * @param array<string,array<string,mixed>> $matches
     * @param array<string,array<string,mixed>> $established
     * @param list<string> $unanswered
     * @param list<string> $excluded
     */
    private function checkMatches(array $matches, array $established, array $unanswered, array $excluded): void
    {
        $this->input->work->checkMemory(112 * (\count($matches) + \count($excluded) + \count($unanswered)));
        AssignmentInput::same(array_keys(array_diff_key($matches, $established)), $unanswered);
        AssignmentInput::same(array_intersect_key($matches, $established), $established);
        foreach ($excluded as $name) {
            AssignmentInput::fresh($matches, $name);
        }
        foreach ([$excluded, $unanswered] as $set) {
            foreach ($set as $name) {
                AssignmentInput::same($this->view->layers[$this->positions[$name]]->membership->exclude !== null, true);
            }
        }
    }

    /**
     * @param list<string> $undecided
     * @param list<string> $unanswered
     * @param list<string> $excluded
     *
     * @return list<string>
     */
    private function contenders(array $undecided, array $unanswered, ?string $first, array $excluded): array
    {
        $stop = $first === null ? \PHP_INT_MAX : $this->positions[$first];
        $this->input->work->checkMemory(112 * (\count($excluded) + \count($undecided)));
        $open = array_flip($undecided);
        AssignmentInput::same(array_intersect_key($open, array_flip($excluded)), []);
        foreach ($undecided as $name) {
            AssignmentInput::same($this->positions[$name] < $stop, true);
        }
        foreach ($unanswered as $name) {
            AssignmentInput::same(isset($open[$name]), $this->positions[$name] < $stop);
        }
        $contenders = $undecided;
        if ($first !== null && $undecided !== []) {
            $contenders[] = $first;
        }
        foreach ($contenders as $name) {
            $this->input->expect(['contenders', $name]);
        }

        return $contenders;
    }
}
