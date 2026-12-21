<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\Assignments;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\Comparison;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\ComparisonResult;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\Pairing;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use WeakReference;

final class MovementPreparation implements MovementPreparationInterface
{
    /** @var WeakReference<DependencyGraphInterface>|null */
    private ?WeakReference $headGraph = null;

    private ?ViewSet $prepared = null;

    /** @var array<string, true> */
    private array $provisionalHeadViews = [];

    private ?ViewBinding $binding = null;

    public function __construct(
        private readonly MovementResults $results = new MovementResults(),
        private readonly ?ExternalSupertypeSourceInterface $previousInstall = null,
    ) {}

    /** @param array<string, true> $provisionalViews */
    public function acceptHead(DependencyGraphInterface $graph, ViewSet $prepared, array $provisionalViews, ViewBinding $binding): void
    {
        $this->headGraph = WeakReference::create($graph);
        $this->prepared = $prepared;
        $this->provisionalHeadViews = $provisionalViews;
        $this->binding = $binding;
    }

    public function reset(): void
    {
        $this->clearComparison();
        $this->headGraph = null;
        $this->prepared = null;
        $this->provisionalHeadViews = [];
        $this->binding = null;
    }

    /** @param array<string, RelativePath|false|null> $changed */
    public function compare(
        DependencyGraphInterface $base,
        DependencyGraphInterface $head,
        array $changed,
        MovementSelection $selection,
    ): MovementStatus {
        $this->clearComparison();
        if ($this->prepared === null || $this->binding === null || $this->headGraph?->get() !== $head) {
            throw new LogicException('Movement comparison requires views prepared for this head graph.');
        }

        $pairs = Pairing::between($base->getClassLikeDeclarations(), $head->getClassLikeDeclarations(), $changed);
        if (!$pairs->available()) {
            return $this->unavailableComparison(Comparison::duplicates($pairs));
        }

        try {
            [, $views, $provisionalViews] = $this->binding->bind($base, self::previousClasses($base), $this->previousInstall);
        } catch (ConfigurationRefusal) {
            return $this->unavailableComparison(MovementStatus::unavailable('base-expansion-refused'));
        }

        return $this->results->publish(Comparison::judge(
            $pairs,
            new Assignments($views, $provisionalViews),
            new Assignments($this->prepared, $this->provisionalHeadViews),
            $selection,
        ));
    }

    /** @return iterable<SymbolPath> */
    private static function previousClasses(DependencyGraphInterface $base): iterable
    {
        // Pairing already rejected duplicate names. Include isolated declarations only once.
        foreach ($base->getClassLikeDeclarations() as $declaration) {
            yield $declaration->logical->symbolPath;
        }
    }

    public function emptyComparison(): MovementStatus
    {
        return $this->results->publish(new ComparisonResult(new MovementStatus('complete')));
    }

    public function unavailableComparison(MovementStatus $failure): MovementStatus
    {
        if ($failure->status !== 'unavailable') {
            $this->clearComparison();

            throw new LogicException('Only an unavailable status can replace a failed comparison.');
        }

        return $this->results->publish(new ComparisonResult($failure));
    }

    public function clearComparison(): void
    {
        $this->results->clear();
    }
}
