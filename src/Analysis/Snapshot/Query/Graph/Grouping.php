<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;

/** @phpstan-type Membership array{groups:list<string>,uncertain:bool,provisional:bool} */
final class Grouping
{
    /** @var array<string,Membership>|null */
    private ?array $memberships = null;
    private bool $uncertain = false;
    private bool $provisional = false;

    private function __construct(
        private readonly AssignmentRead $facts,
        private readonly QuestionNames $questions,
        private readonly ?string $view,
        private readonly int $depth,
    ) {}

    public static function resolve(AssignmentRead $facts, QuestionNames $names, string $selector): self
    {
        if (str_starts_with($selector, 'view:')) {
            return new self($facts, $names, $names->view($facts, substr($selector, 5)), 0);
        }
        if (preg_match('/\Anamespace:([1-9][0-9]*)\z/', $selector, $parts) === 1) {
            return new self($facts, $names, null, (int) $parts[1]);
        }

        throw new InvalidArgumentException('Expected view:<name> or namespace:<depth>.');
    }

    /** @return list<string> */
    public function names(): array
    {
        if ($this->view !== null) {
            // Declared layers remain valid filters even when no class currently belongs to them.
            return $this->facts->metadata($this->view)['layers'];
        }
        $names = [];
        foreach ($this->facts->observedNames() as $class) {
            $name = $this->prefix($class);
            $names[$name] = $name;
        }

        return array_values($names);
    }

    /** @return iterable<string,Membership> */
    public function assignments(): iterable
    {
        if ($this->view === null) {
            throw new InvalidArgumentException('Expected an architecture view.');
        }

        return (new ViewQuery())->groupings($this->facts, $this->view);
    }

    /** @return callable(string,string,string):bool */
    public function returnMarks(): callable
    {
        $marks = [];
        foreach ($this->view === null ? [] : $this->facts->policy($this->view)['allow'] as $entry) {
            foreach ($entry['targets'] as $target) {
                if ($target['allowCycle'] === true) {
                    // Marks require exact names. A null relation filter admits every kind.
                    $kinds = array_fill_keys($target['relations'] ?? ['*'], true);
                    $marks[$entry['source']][$target['target']] = $kinds + ($marks[$entry['source']][$target['target']] ?? []);
                }
            }
        }

        return static fn(string $from, string $to, string $kind): bool => isset($marks[$from][$to]['*']) || isset($marks[$from][$to][$kind]);
    }

    /** @return Membership */
    public function membership(string $class): array
    {
        if ($this->view === null) {
            return ['groups' => [$this->prefix($class)], 'uncertain' => false, 'provisional' => false];
        }

        return $this->viewMemberships($this->view)[$class] ?? throw new InvalidArgumentException('Missing endpoint assignment.');
    }

    /** @return array<string,Membership> */
    private function viewMemberships(string $view): array
    {
        return $this->memberships ??= iterator_to_array((new ViewQuery())->groupings($this->facts, $view));
    }

    /**
     * The namespace of an external class is no part of the project. A layer over external classes is
     * a decision of the view and stays.
     *
     * @return Membership
     */
    public function projectMembership(string $class): array
    {
        return $this->view === null && !$this->questions->isDeclared($class)
            ? ['groups' => [], 'uncertain' => false, 'provisional' => false]
            : $this->membership($class);
    }

    /** Declared classes whose links the matrix cannot place. Every declared class has a namespace group. */
    public function unassigned(): int
    {
        $count = 0;
        foreach ($this->view === null ? [] : $this->viewMemberships($this->view) as $class => $membership) {
            if (($membership['uncertain'] || $membership['groups'] === []) && $this->questions->isDeclared($class)) {
                ++$count;
            }
        }

        return $count;
    }

    /** @return list<string> */
    public function reached(string $class): array
    {
        $membership = $this->membership($class);
        $this->uncertain = $this->uncertain || $membership['uncertain'];
        $this->provisional = $this->provisional || $membership['provisional'];

        return $membership['groups'];
    }

    /** @return array{uncertain:bool,provisional:bool} */
    public function coverage(): array
    {
        return ['uncertain' => $this->uncertain, 'provisional' => $this->provisional];
    }

    private function prefix(string $class): string
    {
        $end = strrpos($class, '\\');
        if ($end === false) {
            return '(global)';
        }
        $offset = 0;
        for ($i = 0; $i < $this->depth; ++$i) {
            $separator = strpos($class, '\\', $offset);
            if ($separator === false || $separator === $end) {
                return substr($class, 0, $end);
            }
            $offset = $separator + 1;
        }

        return substr($class, 0, $offset - 1);
    }
}
