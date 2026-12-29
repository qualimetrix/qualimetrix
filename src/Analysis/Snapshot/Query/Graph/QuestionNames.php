<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use UnexpectedValueException;

/** Class identity comes from the verified graph; view and group labels retain their exact spelling. */
final readonly class QuestionNames
{
    /**
     * @param array<string,string> $canonicalByFold
     * @param array<string,string> $statusByFold
     */
    public function __construct(private array $canonicalByFold, private array $statusByFold, private int $limit) {}

    public function subject(string $name): string
    {
        return $this->resolve($name, $this->canonicalByFold);
    }

    public function isDeclared(string $class): bool
    {
        return ($this->statusByFold[ClassNameSpelling::fold($class)] ?? null) === 'declared';
    }

    /** A recorded endpoint must resolve exactly, without interactive short-name hints. */
    public function endpoint(string $spelling): string
    {
        return self::canonical($this->canonicalByFold, $spelling);
    }

    /** @param array<string,string> $canonicalByFold */
    public static function canonical(array $canonicalByFold, string $spelling): string
    {
        return $canonicalByFold[ClassNameSpelling::fold($spelling)]
            ?? throw new UnexpectedValueException('Missing graph endpoint.');
    }

    public function status(string $name): string
    {
        return $this->statusByFold[ClassNameSpelling::fold($name)]
            ?? throw new UnexpectedValueException('Missing graph status.');
    }

    public function observed(AssignmentRead $facts, string $name): string
    {
        $nodes = [];
        foreach ($facts->observedNames() as $canonical) {
            $nodes[ClassNameSpelling::fold($canonical)] = $canonical;
        }

        return $this->resolve($name, $nodes);
    }

    /** @param array<string,string> $nodes */
    private function resolve(string $name, array $nodes): string
    {
        $fold = ClassNameSpelling::fold(ltrim($name, '\\'));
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

        return $hints->unique('class') ?? $hints->unknown('class', $name, $this->declared($nodes));
    }

    /**
     * @param array<string,string> $nodes
     *
     * @return iterable<string>
     */
    private function declared(array $nodes): iterable
    {
        foreach ($nodes as $canonical) {
            if ($this->isDeclared($canonical)) {
                yield $canonical;
            }
        }
    }

    public function view(AssignmentRead $facts, string $view): string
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
