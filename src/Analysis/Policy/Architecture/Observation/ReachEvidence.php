<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use WeakMap;

/**
 * A directive sweep changes the population session but retains the prepared views.
 * Neither cached value holds its key or the closure that produced it.
 *
 * @phpstan-type Routes array{routes:list<array{view:string,ban:string,path:non-empty-list<Dependency>}>,gaps:list<array{view:string,ban:string,edge:Dependency,ordinal:int}>}
 * @phpstan-type Complement array{roots:list<string>,possible:list<string>,uncertain:list<string>,unreached:list<string>,gap:bool}
 */
final class ReachEvidence
{
    /** @var Routes|null */
    private ?array $routes = null;
    /** @var Complement|null */
    private ?array $complement = null;
    /** @var array<string,true> */
    private array $invocationGaps = [];

    private function __construct(private readonly ReachOutput $output) {}

    public static function forViews(ViewSet $views): self
    {
        /** @var WeakMap<ViewSet,self> $generations */
        static $generations = new WeakMap();

        return $generations[$views] ??= new self(new ReachOutput($views->maxReachOutputBytes));
    }

    public function reserveGap(string $producer): void
    {
        if (!isset($this->invocationGaps[$producer])) {
            $this->output->reserveResult([$producer]);
            $this->invocationGaps[$producer] = true;
        }
    }

    /**
     * @param Closure(ReachOutput): Routes $evaluate
     *
     * @return Routes
     */
    public function routes(Closure $evaluate): array
    {
        return $this->routes ??= $evaluate($this->output);
    }

    /**
     * @param Closure(ReachOutput): Complement $evaluate
     *
     * @return Complement
     */
    public function complement(Closure $evaluate): array
    {
        return $this->complement ??= $evaluate($this->output);
    }
}
