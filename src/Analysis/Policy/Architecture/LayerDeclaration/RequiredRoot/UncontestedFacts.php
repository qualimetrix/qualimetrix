<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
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
    private readonly ClassContextFactory $contexts;

    /** @param array<string, true> $conflicts */
    public function __construct(private readonly DependencyFactsInterface $graph, array $conflicts, RootWork $budget)
    {
        $work = $budget->assignment;
        $this->facts = ['bodies' => [], 'edges' => [], 'affected' => $conflicts];
        foreach ($graph->getClassLikeDeclarations() as $body) {
            $work->reserve(1);
            if (!isset($conflicts[strtolower($body->logical->symbolPath->toString())])) {
                $this->facts['bodies'][] = $body;
            }
        }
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
        $this->contexts = new ClassContextFactory($work);
        $this->contexts->bindGraph($this, []);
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

    public function registry(LayerRegistry $registry): LayerRegistry
    {
        return new LayerRegistry($registry->definitions(), $this->contexts, $registry->provisionalLayers);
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
