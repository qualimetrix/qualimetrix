<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowVerdict;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/** One observed name in one independently bound view, without publication decisions. */
final readonly class ViewAssignment
{
    public string $viewName;
    public bool $edgeEndOnly;

    /** @var list<LayerMatch> */
    public array $matches;

    /** @var list<string> */
    public array $excluded;

    /** @var list<string> */
    public array $unansweredExcludes;

    /** @var list<string> */
    public array $undecided;

    /** @var list<string> */
    public array $contenders;

    /** @var list<string> */
    public array $chainStopsAt;

    /** @var list<LayerMatch> */
    public array $established;

    /** @var list<LayerShadowVerdict> */
    public array $shadowVerdicts;

    public function __construct(ViewDefinition $view, public string $observedName)
    {
        $registry = $view->registry();
        $this->viewName = $view->name();
        $this->edgeEndOnly = self::isEdgeEndOnly($view, $observedName);
        $path = SymbolPath::fromClassFqn($observedName);
        $this->established = $registry->establishedMatches($path);
        $this->shadowVerdicts = LayerShadowing::verdicts($this->established);
        $this->matches = $registry->resolveAll($path);
        $this->excluded = $registry->excludedLayers($path);
        $this->unansweredExcludes = $registry->unansweredExcludeLayers($path);
        $this->undecided = $registry->undecidedLayers($path);
        $this->contenders = $registry->contenders($path);
        $this->chainStopsAt = $registry->chainStopsAt($path);
    }

    private static function isEdgeEndOnly(ViewDefinition $view, string $name): bool
    {
        $factory = $view->registry()->contextFactory();
        if (!$factory->completedForAssignments || $factory->cachedObserved($name) === null) {
            throw new LogicException('A view assignment requires a completed reference.');
        }

        // Builtins can have known declaration facts without being analysed.
        return !$factory->analysed->contains($name);
    }
}
