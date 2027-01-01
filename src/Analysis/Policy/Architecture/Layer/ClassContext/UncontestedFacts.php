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
    private ClassContextFactory $contexts;
    /** @var list<SymbolPath> All names can still witness a template, even with an uncertain header. */
    public private(set) array $universe;
    /** @var array<string, list<string>> */
    private array $dependents = [];

    /** @param array<string, true> $conflicts */
    public function __construct(
        private readonly DependencyFactsInterface $graph,
        private readonly array $conflicts,
        private readonly AssignmentWork $work,
    ) {}

    /** All views use the same observations, including the first answer for each independent witness. */
    public function bindWitnesses(ClassContextFactory $accepted): ClassContextFactory
    {
        if (isset($this->contexts)) {
            return $this->contexts;
        }
        $this->facts = ['bodies' => [], 'edges' => [], 'affected' => []];
        [$project, $analysed] = $this->declarations();
        $this->relations();
        [$contexts, $installed] = $accepted->observations();
        foreach ($contexts as $context) {
            $source = $this->fold($context->fqn);
            $this->links($source, $context->parentClasses);
            $this->links($source, $context->interfaces);
        }
        foreach ($installed as $query => $answer) {
            $source = $this->fold($query);
            if ($answer->declaredSpelling !== null) {
                $this->alias($source, $this->fold($answer->declaredSpelling));
            }
            if ($answer->parent !== null) {
                $this->link($source, $this->fold($answer->parent));
            }
            $this->links($source, $answer->interfaces);
            $this->links($source, $answer->traits);
        }
        $this->propagate();
        $this->dependents = [];
        $isolated = new ClassContextFactory($this->work, projection: [
            'project' => $project,
            'conflicts' => $this->conflicts,
            'observed' => [$contexts, $installed],
            'fold' => $this->fold(...),
        ]);
        $isolated->bindGraph($this, $analysed);
        foreach ($analysed as $path) {
            $this->work->path($path);
            if (!isset($this->facts['affected'][strtolower($path->toString())])) {
                $isolated->reuseObserved($accepted, $path);
            }
        }

        return $this->contexts = $isolated;
    }

    /** @return array{array<string, SymbolPath>, list<SymbolPath>} */
    private function declarations(): array
    {
        $work = $this->work;
        $universe = $analysed = [];
        foreach ($this->graph->getClassLikeDeclarations() as $body) {
            $work->reserve(3);
            $path = $body->logical->symbolPath;
            $work->path($path);
            $name = strtolower($path->toString());
            $work->growing(\count($universe));
            $universe[$name] = $path;
            if (!isset($this->conflicts[$name])) {
                $work->checkMemory(2 * AssignmentWork::growth(\count($analysed), 16));
                $this->facts['bodies'][] = $body;
                $analysed[] = $path;
            }
        }
        $work->checkMemory(32 * \count($universe) + 128 * \count($analysed));
        $this->universe = array_values($universe);

        return [$universe, $analysed];
    }

    private function relations(): void
    {
        $work = $this->work;
        foreach ($this->graph->getDeclarationDependencies() as $edge) {
            $work->reserve(1);
            $work->path($edge->sourceLogical());
            $work->path($edge->targetLogical());
            $source = strtolower($edge->sourceLogical()->toString());
            if (isset($this->conflicts[$source]) || $edge->describesNestedAnonymousClass) {
                continue;
            }
            $work->appending(\count($this->facts['edges']));
            $this->facts['edges'][] = $edge;
            if ($edge->type !== DependencyType::Attribute) {
                $this->link($source, strtolower($edge->targetLogical()->toString()));
            }
        }
    }

    private function fold(string $name): string
    {
        $this->work->reserve(1, upcoming: \strlen($name) + 32);
        $this->work->bytes(\strlen($name));

        return strtolower($name);
    }

    private function alias(string $source, string $declared): void
    {
        if ($source !== $declared) {
            $this->link($source, $declared);
            $this->link($declared, $source);
        }
    }

    /** @param list<string> $targets */
    private function links(string $source, array $targets): void
    {
        foreach ($targets as $target) {
            $this->link($source, $this->fold($target));
        }
    }

    private function link(string $source, string $target): void
    {
        $this->work->reserve(1, upcoming: 256 + AssignmentWork::growth(\count($this->dependents))
            + AssignmentWork::growth(\count($this->dependents[$target] ?? []), 16));
        $this->dependents[$target][] = $source;
    }

    private function propagate(): void
    {
        $this->work->reserve(\count($this->conflicts), upcoming: 128 * \count($this->conflicts));
        $queue = array_keys($this->conflicts);
        $this->facts['affected'] = $this->conflicts;
        for ($i = 0; isset($queue[$i]); ++$i) {
            $this->work->reserve(1 + \count($this->dependents[$queue[$i]] ?? []));
            foreach ($this->dependents[$queue[$i]] ?? [] as $child) {
                if (!isset($this->facts['affected'][$child])) {
                    $this->work->checkMemory(112 * \count($queue));
                    $this->facts['affected'][$child] = true;
                    $queue[] = $child;
                }
            }
        }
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
