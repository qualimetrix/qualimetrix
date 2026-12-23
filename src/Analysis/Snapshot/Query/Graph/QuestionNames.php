<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Core\Symbol\ClassNameSpelling;

/** Class identity comes from the verified graph; view and group labels retain their exact spelling. */
final readonly class QuestionNames
{
    public function __construct(private GraphObservation $graph, private int $limit) {}

    public function subject(string $name): string
    {
        $fold = ClassNameSpelling::fold(ltrim($name, '\\'));
        $nodes = $this->graph->input->canonicalByFold;
        if (isset($nodes[$fold])) {
            return $nodes[$fold];
        }
        $hints = new NameHints($this->limit);
        if (!str_contains($name, '\\')) {
            foreach ($nodes as $key => $canonical) {
                if (NameHints::shortName($key) === $fold) {
                    $hints->add($canonical);
                }
            }
        }

        return $hints->unique('class') ?? $hints->unknown('class', $name, $this->declared());
    }

    public function observed(AssignmentEvidence $facts, string $name): string
    {
        $class = $this->subject($name);
        if (!\in_array($class, $facts->observedNames(), true)) {
            (new NameHints($this->limit))->unknown('class', $name, $this->declared());
        }

        return $class;
    }

    /** @return iterable<string> */
    private function declared(): iterable
    {
        foreach ($this->graph->statusByFold as $key => $status) {
            if ($status === 'declared') {
                yield $this->graph->input->canonicalByFold[$key];
            }
        }
    }

    public function view(AssignmentEvidence $facts, string $view): string
    {
        $names = $facts->viewNames();
        if (!\in_array($view, $names, true)) {
            (new NameHints($this->limit))->unknown('view', $view, $names);
        }

        return $view;
    }

    /** @param list<string> $labels */
    public function label(string $subject, string $name, array $labels): string
    {
        $fold = ClassNameSpelling::fold($name);
        $hints = new NameHints($this->limit);
        foreach ($labels as $label) {
            if ($label === $name) {
                return $label;
            }
            if (ClassNameSpelling::fold($label) === $fold) {
                $hints->add($label);
            }
        }

        return $hints->unique($subject) ?? $hints->unknown($subject, $name, $labels);
    }
}
