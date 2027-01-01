<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Cut conflicting headers before asking the same membership engine about
 * their dependents. Incoming edges remain facts, including a direct parent
 * name. Never bind an external reader for this conservative second opinion.
 */
final class UncontestedFacts implements DependencyFactsInterface
{
    /** @var array{bodies: list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration>, edges: list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency>, affected: array<string, true>} */
    private array $facts;
    public readonly ClassContextFactory $contexts;
    /** @var list<SymbolPath> All names can still witness a template, even with an uncertain header. */
    public readonly array $universe;
    private bool $witnessesBound = false;

    /** @param array<string, true> $conflicts */
    public function __construct(private readonly DependencyFactsInterface $graph, array $conflicts, AssignmentWork $work)
    {
        $this->facts = ['bodies' => [], 'edges' => [], 'affected' => $conflicts];
        $universe = $analysed = [];
        foreach ($graph->getClassLikeDeclarations() as $body) {
            $work->reserve(3);
            $path = $body->logical->symbolPath;
            $work->path($path);
            $name = strtolower($path->toString());
            $universe[$name] = $path;
            if (!isset($conflicts[$name])) {
                $this->facts['bodies'][] = $body;
                $analysed[] = $path;
            }
        }
        $work->checkMemory(32 * \count($universe) + 128 * \count($analysed));
        $this->universe = array_values($universe);
        unset($universe);
        $this->relations($graph, $conflicts, $work);
        $this->contexts = new ClassContextFactory($work);
        $this->contexts->bindGraph($this, $analysed);
    }

    /** @param array<string, true> $conflicts */
    private function relations(DependencyFactsInterface $graph, array $conflicts, AssignmentWork $work): void
    {
        $dependents = [];
        foreach ($graph->getDeclarationDependencies() as $edge) {
            $work->reserve(1);
            $work->path($edge->sourceLogical());
            $work->path($edge->targetLogical());
            $source = strtolower($edge->sourceLogical()->toString());
            if (isset($conflicts[$source]) || $edge->describesNestedAnonymousClass) {
                continue;
            }
            $this->facts['edges'][] = $edge;
            if ($edge->type !== DependencyType::Attribute) {
                $dependents[strtolower($edge->targetLogical()->toString())][] = $source;
            }
        }
        $this->propagate($dependents);
    }

    /** @param array<string, list<string>> $dependents */
    private function propagate(array $dependents): void
    {
        $queue = array_keys($this->facts['affected']);
        for ($i = 0; isset($queue[$i]); ++$i) {
            foreach ($dependents[$queue[$i]] ?? [] as $child) {
                if (!isset($this->facts['affected'][$child])) {
                    $this->facts['affected'][$child] = true;
                    $queue[] = $child;
                }
            }
        }
    }

    public function affects(SymbolPath $class): bool
    {
        return isset($this->facts['affected'][strtolower($class->toString())]);
    }

    /** Every prepared view shares the same accepted class contexts. */
    public function bindWitnesses(ClassContextFactory $accepted): void
    {
        if ($this->witnessesBound) {
            return;
        }
        foreach ($this->universe as $path) {
            if (!$this->affects($path)) {
                $this->contexts->reuseObserved($accepted, $path);
            }
        }
        $this->witnessesBound = true;
    }

    public function getClassLikeDeclarations(): array
    {
        return $this->facts['bodies'];
    }

    public function getDeclarationDependencies(): array
    {
        return $this->facts['edges'];
    }

    public function getOrdinaryClasses(): array
    {
        return $this->graph->getOrdinaryClasses();
    }

    public function getAllDependencies(): array
    {
        // The spelling index needs the original spellings even for cut headers.
        return $this->graph->getAllDependencies();
    }
}
