<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Scope of a negative answer. A selected directory never bounds all callers by itself. */
final class ConsumerScope
{
    /** @var array<string, true> */
    private array $omitted = [];
    /** @var array<string, list<string>> Necessary source patterns, empty when a suffix may suffice. */
    private array $layers = [];
    private bool $namesOnly;

    public function __construct(private readonly DirectionPopulation $population, ViewDefinition $view)
    {
        $this->namesOnly = !$view->hasTemplates();
        $roots = $view->declarations->requiredRoots;
        foreach ($population->evidence->files as $file => $state) {
            $population->work->record([$file]);
            if ($state !== 'analyzed' && ($root = $roots->deepestRoot($file)) !== null) {
                $this->omitted[$root] = true;
            }
        }
        foreach ($view->layers() as $layer) {
            $population->work->reserve(1);
            $this->layers[$layer->name] = $layer->membership->suffix === [] ? $layer->membership->patterns : [];
            foreach ([$layer->membership, $layer->membership->exclude] as $side) {
                if ($side !== null && [$side->attributes, $side->memberAttributes, $side->extends, $side->implements] !== [[], [], [], []]) {
                    $this->namesOnly = false;
                }
            }
        }
    }

    public function problem(DirectionUse $use): ?string
    {
        $live = $this->population->evidence;
        foreach ($use->roots as $root) {
            if (!isset($live->directories[$root]) || isset($this->omitted[$root])) {
                return "Required consumer root \"$root\" is missing or has omitted PHP files.";
            }
        }
        if ($this->population->complete) {
            return null;
        }
        if (!$this->population->selected()) {
            return $this->population->selectionProblem();
        }
        if (!$this->namesOnly || !$this->excludesRemovedCode($this->layers[$use->from])) {
            return 'Removed code could supply a consumer or change an endpoint assignment.';
        }

        return null;
    }

    public function exists(string $layer): bool
    {
        return isset($this->layers[$layer]);
    }

    /**
     * A namespace exclusion can rule out another declaration of this name.
     * It cannot rule out a missing parent or a new template witness elsewhere.
     */
    public function knowsSpelling(SymbolPath $path): bool
    {
        return $this->population->complete || ($this->namesOnly && $this->population->selected()
            && $this->population->scope->judgesExactNamespace((string) $path->namespace));
    }

    /** @param list<string> $patterns */
    private function excludesRemovedCode(array $patterns): bool
    {
        if ($patterns === []) {
            return false;
        }
        $scope = $this->population->scope;
        foreach ($patterns as $pattern) {
            $this->population->work->compilation(\strlen($pattern), 1);
            $compiled = CapturePattern::compile($pattern);
            if ($compiled->exactName !== null) {
                $namespace = SymbolPath::fromClassFqn($compiled->exactName)->namespace;
                if (!$scope->judgesExactNamespace((string) $namespace)) {
                    return false;
                }
                continue;
            }
            $prefix = $compiled->literalSubtreePrefix();
            if ($prefix === null || !$scope->judgesNamespaceSubtree(rtrim($prefix, '\\'))) {
                return false;
            }
            // A bare pattern also accepts the class with that name in its parent namespace.
            if ($prefix === $pattern && !$scope->judgesExactNamespace((string) SymbolPath::fromClassFqn($prefix)->namespace)) {
                return false;
            }
        }

        return true;
    }
}
