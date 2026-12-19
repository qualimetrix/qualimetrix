<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Core\Symbol\MetricSubject;

/** Exact source and logical target identify the edge. Each owned target contributes one count unit. */
abstract readonly class LayerEdgeFinding
{
    /** @param array{view: string, source: string, target: string, type: string} $identity */
    abstract protected function occurrence(array $identity): OccurrenceKey;

    abstract protected function describeLayers(string $source, string $target): string;

    /** @return list<ForbiddenEdge> */
    abstract protected static function edges(LayerEvidence $evidence): array;

    abstract protected static function recommendation(LayerEvidence $evidence, ForbiddenEdge $edge): string;

    /**
     * @param array<string, LayerEvidence> $views
     *
     * @return list<Finding>
     */
    public static function forViews(AnalysisContext $context, array $views, string $ruleName, Severity $severity): array
    {
        $findings = [];
        $ownedTargets = null;
        foreach ($views as $evidence) {
            foreach (static::edges($evidence) as $edge) {
                $ownedTargets ??= OwnedLayerTargets::fromDeclarations($context->metrics->allDeclarations());
                $finding = new static(
                    dependency: $edge->dependency,
                    fromMatch: $edge->fromMatch,
                    toMatch: $edge->toMatch,
                    ownedTargets: $ownedTargets->forLogical($edge->dependency->targetLogical()),
                    ruleName: $ruleName,
                    severity: $severity,
                    recommendation: static::recommendation($evidence, $edge),
                );
                array_push($findings, ...$finding->toFindings($evidence->architecture->name(), $evidence->message('')));
            }
        }

        return $findings;
    }

    final public function __construct(
        private Dependency $dependency,
        private LayerMatch $fromMatch,
        private LayerMatch $toMatch,
        /** @var list<MetricSubject> */
        private array $ownedTargets,
        private string $ruleName,
        private Severity $severity,
        private string $recommendation,
    ) {}

    /**
     * @return list<Finding>
     */
    public function toFindings(string $view, string $messagePrefix = ''): array
    {
        $finding = $this->toFinding($view, $messagePrefix);

        return array_fill(0, max(1, \count($this->ownedTargets)), $finding);
    }

    private function toFinding(string $view, string $messagePrefix): Finding
    {
        $location = $this->dependency->location;
        $file = $location->file();
        $line = $location->line();
        if ($file === null || $line === null) {
            throw new LogicException('Layer violation findings require an exact dependency location.');
        }

        $evidence = [
            'view' => $view,
            'source' => $this->dependency->source->toCanonical(),
            'target' => $this->dependency->targetLogical()->toCanonical(),
            'type' => $this->dependency->type->value,
        ];

        return new Finding(
            location: new Location($file, $line, precise: true),
            subject: MetricSubject::declaration($this->dependency->source),
            symbolPath: $this->dependency->sourceLogical(),
            ruleName: $this->ruleName,
            code: $this->ruleName,
            message: $messagePrefix . \sprintf(
                '%s (%s → %s, %s)%s',
                $this->describeLayers($this->fromMatch->layerName, $this->toMatch->layerName),
                $this->dependency->sourceLogical()->toString(),
                $this->dependency->targetLogical()->toString(),
                $this->dependency->type->description(),
                self::describeMatchTrailer($this->fromMatch, $this->toMatch),
            ),
            severity: $this->severity,
            recommendation: $this->recommendation,
            dependencyTarget: $this->dependency->targetLogical(),
            dependencyType: $this->dependency->type,
            occurrenceKey: $this->occurrence($evidence),
            view: $view,
        );
    }

    private static function describeMatchTrailer(LayerMatch $fromMatch, LayerMatch $toMatch): string
    {
        if (self::isPlainPatternMatch($fromMatch) && self::isPlainPatternMatch($toMatch)) {
            return '';
        }

        return \sprintf(
            ' [source matched by %s; target matched by %s]',
            self::describeCriteriaList($fromMatch->matchedCriteria),
            self::describeCriteriaList($toMatch->matchedCriteria),
        );
    }

    private static function isPlainPatternMatch(LayerMatch $match): bool
    {
        return \count($match->matchedCriteria) === 1
            && $match->matchedCriteria[0]->kind === MatchedCriterionKind::Pattern;
    }

    /**
     * @param list<MatchedCriterion> $criteria
     */
    private static function describeCriteriaList(array $criteria): string
    {
        return implode(', ', array_map(
            static fn(MatchedCriterion $criterion): string => $criterion->describe(),
            $criteria,
        ));
    }
}
