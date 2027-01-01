<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Conflicting headers, installed spelling corrections and project declarations
 * of PHP types activate a second opinion. Propagate their effects before
 * reusing independent observations. Only witnesses and unresolved subjects
 * need the isolated graph, which never binds an external reader.
 */
final class UncontestedFacts implements DependencyFactsInterface
{
    /** @var array{bodies: list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration>, edges: list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency>} */
    private array $facts = ['bodies' => [], 'edges' => []];
    /** @var list<SymbolPath> */
    private array $analysed;
    private ClassContextFactory $contexts;
    /** @var list<SymbolPath> All names can still witness a template, even with an uncertain header. */
    public private(set) array $universe;
    /** @var array<string, list<string>> */
    private array $dependents = [];
    /** @var array<string, true> */
    private array $affected = [];
    /** @var array<string, string> Exact installed references whose target spelling changes. */
    private array $targets = [];
    /** @var array<string, true> */
    private array $builtins = [];
    private bool $inspected = false;
    /** @var Closure(string):bool */
    private Closure $reusable;

    /**
     * @param array<string, true> $conflicts
     * @param array<string, SymbolPath> $project
     */
    public function __construct(
        private readonly DependencyFactsInterface $graph,
        private readonly array $conflicts,
        private readonly AssignmentWork $work,
        private array $project = [],
    ) {}

    /** Inspect exact installation answers before a view can take the direct path. */
    public function forPlacement(ClassContextFactory $accepted): ?self
    {
        if (!$this->inspected) {
            if ($this->project === []) {
                $this->analysed = $this->declarations();
            }
            $this->inspect($accepted);
            $this->inspected = true;
        }

        return $this->affected === [] ? null : $this;
    }

    private function inspect(ClassContextFactory $accepted): void
    {
        $this->work->reserve(\count($this->conflicts), upcoming: 80 * \count($this->conflicts));
        $this->affected = $this->conflicts;
        foreach ($this->project as $name => $path) {
            $this->work->reserve(1, upcoming: \strlen($name) + 32);
            $this->work->bytes(\strlen($name));
            $builtin = PhpBuiltinClassRegistry::canonicalName($name);
            if ($builtin !== null) {
                $this->seed($name);
                $this->work->reserve(2, upcoming: 1024 + AssignmentWork::growth(\count($this->builtins)));
                $this->builtins[$builtin] = true;
            }
        }
        [, $installed] = $accepted->observations();
        foreach ($installed as $query => $answer) {
            $source = $this->fold($query);
            if ($answer->declaredSpelling !== null && $source !== ($declared = $this->fold($answer->declaredSpelling))) {
                $this->link($source, $declared);
                $this->link($declared, $source);
            }
            foreach (InstalledFacts::targets($answer) as $name) {
                $key = $this->fold($name);
                $this->link($source, $key);
                $this->work->bytes(\strlen($name), 2);
                $this->work->checkMemory(2 * \strlen($name) + 64);
                $canonical = HeaderSources::installedSpelling($name, $this->project[$key] ?? null);
                if ($canonical !== $name) {
                    $this->seed($source);
                    $this->work->growing(\count($this->targets));
                    $this->targets[$name] = $canonical;
                }
            }
        }
    }

    private function seed(string $name): void
    {
        $this->work->reserve(1);
        $this->work->growing(\count($this->affected));
        $this->affected[$name] = true;
    }

    /** @return Closure(string):bool Test an exact physical declaration name after propagation. */
    public function prepareReuse(ClassContextFactory $accepted): Closure
    {
        if (isset($this->reusable)) {
            return $this->reusable;
        }
        $this->forPlacement($accepted);
        $projectStringable = $this->relations();
        [$contexts] = $accepted->observations();
        foreach ($contexts as $context) {
            $source = $this->fold($context->fqn);
            if (!$context->implicitStringableKnown && $projectStringable) {
                $this->seed($source);
            }
            foreach ([$context->parentClasses, $context->interfaces] as $targets) {
                foreach ($targets as $target) {
                    $this->link($source, $this->fold($target));
                }
            }
        }
        $this->propagate();
        $this->dependents = [];
        $work = $this->work;
        $project = $this->project;
        $affected = $this->affected;
        // Physical declarations charge their path before dispatch. The project
        // index holds that same path for every undisputed declaration.
        return $this->reusable = static function (string $fqn) use ($work, $project, $affected, $accepted): bool {
            $name = strtolower($fqn);
            $path = $project[$name] ?? null;
            if ($path === null) {
                return false;
            }
            $work->path($path);
            return !isset($affected[$name]) && $path->toString() === $fqn && $accepted->cachedPath($path->toCanonical()) !== null;
        };
    }

    private function propagate(): void
    {
        $this->work->reserve(\count($this->affected), upcoming: 128 * \count($this->affected));
        $queue = array_keys($this->affected);
        for ($i = 0; isset($queue[$i]); ++$i) {
            $children = $this->dependents[$queue[$i]] ?? [];
            $this->work->reserve(1 + \count($children));
            foreach ($children as $child) {
                if (!isset($this->affected[$child])) {
                    $this->work->checkMemory(112 * \count($queue));
                    $this->affected[$child] = true;
                    $queue[] = $child;
                }
            }
        }
    }

    /** All views use the same observations, including the first answer for each independent witness. */
    public function bindWitnesses(ClassContextFactory $accepted): ClassContextFactory
    {
        if (isset($this->contexts)) {
            return $this->contexts;
        }
        $this->prepareReuse($accepted);
        [$contexts, $installed] = $accepted->observations();
        $isolated = new ClassContextFactory($this->work, projection: [
            'doubts' => $accepted->methodDoubts(),
            'project' => $this->project,
            'targets' => $this->targets,
            'builtins' => $this->builtins,
            'conflicts' => $this->conflicts,
            'observed' => [$contexts, $installed],
            'fold' => $this->fold(...),
        ]);
        $isolated->bindProjection($accepted, $this->graph, $this, $this->analysed);
        $this->work->reserve(\count($this->project));
        foreach ($this->project as $name => $path) {
            if (!isset($this->affected[$name])) {
                $isolated->reuseObserved($accepted, $path);
            }
        }

        return $this->contexts = $isolated;
    }

    /** @return list<SymbolPath> */
    private function declarations(): array
    {
        $work = $this->work;
        $analysed = [];
        foreach ($this->graph->getClassLikeDeclarations() as $body) {
            $work->reserve(3);
            $path = $body->logical->symbolPath;
            $work->path($path);
            $name = strtolower($path->toString());
            if (!isset($this->project[$name])) {
                $work->growing(\count($this->project));
                $this->project[$name] = $path;
            }
            if (!isset($this->conflicts[$name])) {
                $work->checkMemory(2 * AssignmentWork::growth(\count($analysed), 16));
                $this->facts['bodies'][] = $body;
                $analysed[] = $path;
            }
        }
        $work->checkMemory(32 * \count($this->project) + 128 * \count($analysed));
        $this->universe = array_values($this->project);

        return $analysed;
    }

    /** Whether a project Stringable can contribute disputed or additional ancestry. */
    private function relations(): bool
    {
        $this->analysed ??= $this->declarations();
        $work = $this->work;
        $projectStringable = isset($this->conflicts['stringable']);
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
                if ($source === 'stringable') {
                    $projectStringable = true;
                }
                $this->link($source, strtolower($edge->targetLogical()->toString()));
            }
        }
        return $projectStringable;
    }

    private function fold(string $name): string
    {
        $this->work->reserve(1, upcoming: \strlen($name) + 32);
        $this->work->bytes(\strlen($name));

        return strtolower($name);
    }

    private function link(string $source, string $target): void
    {
        $this->work->reserve(1, upcoming: 256 + AssignmentWork::growth(\count($this->dependents))
            + AssignmentWork::growth(\count($this->dependents[$target] ?? []), 16));
        $this->dependents[$target][] = $source;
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
