<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Query\Graph\Grouping;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use UnexpectedValueException;

/** @phpstan-import-type Membership from Grouping */
final class JoinPopulation
{
    /** @var array<string,Membership> */
    private array $owners = [];
    /** @var array<string,list<string>> */
    private array $declarations = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(
        private readonly GraphObservation $graph,
        AssignmentRead $facts,
        string $view,
        Closure $checkpoint,
    ) {
        $checkpoint(4096 + 32 * \count($graph->input->canonicalByFold));
        $names = $facts->observedNames();
        foreach ((new ViewQuery())->groupings($facts, $view) as $name => $membership) {
            $checkpoint(2048 + 96 * \count($this->owners));
            if (isset($this->owners[$name])) {
                throw new UnexpectedValueException('Duplicate view assignment.');
            }
            $this->owners[$name] = $membership;
        }
        foreach ($names as $name) {
            if (!isset($this->owners[$name])) {
                throw new UnexpectedValueException('Missing view assignment.');
            }
        }
        if (\count($this->owners) !== \count($names)) {
            throw new UnexpectedValueException('Unexpected view assignment.');
        }
        foreach ($graph->input->declarations as $position => $fact) {
            $checkpoint(4096 + 128 * $position);
            $path = $fact->declaration;
            $this->declarations[$this->canonical($path->logical->toString())][] = $path->toCanonical();
        }
    }

    public function canonical(string $observed): string
    {
        return $this->graph->input->canonicalByFold[ClassNameSpelling::fold($observed)];
    }

    /** @return list<string> */
    public function declarations(string $name): array
    {
        return $this->declarations[$name] ?? [];
    }

    public function status(string $name): string
    {
        return $this->graph->statusByFold[ClassNameSpelling::fold($name)];
    }

    public function exclusion(string $name): ?string
    {
        $membership = $this->owners[$name] ?? null;
        if ($membership === null) {
            return 'outside';
        }
        if ($membership['uncertain']) {
            return 'uncertain';
        }

        return $membership['groups'] === [] ? 'unassigned' : null;
    }

    /** Only called after both endpoints have passed the certainty check. */
    public function owner(string $name): string
    {
        return $this->owners[$name]['groups'][0];
    }
}
