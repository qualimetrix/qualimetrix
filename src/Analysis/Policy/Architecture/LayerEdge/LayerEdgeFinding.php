<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerEdge;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ForbiddenEdge;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Core\Symbol\MetricSubject;

/** Exact source and logical target identify the edge. Each owned target contributes one count unit. */
abstract readonly class LayerEdgeFinding
{
    /** @param array{view: string, source: string, target: string, type: string} $identity */
    abstract protected function occurrence(array $identity): OccurrenceKey;

    abstract protected function describeLayers(string $source, string $target): string;

    /** @return list<ForbiddenEdge> */
    abstract public static function edges(LayerEvidence $evidence): array;

    abstract public static function recommendation(LayerEvidence $evidence, ForbiddenEdge $edge): string;

    final public function __construct(
        private ForbiddenEdge $edge,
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
        $dependency = $this->edge->dependency;
        $location = $dependency->location;
        $file = $location->file();
        $line = $location->line();
        if ($file === null || $line === null) {
            throw new LogicException('Layer violation findings require an exact dependency location.');
        }

        $evidence = [
            'view' => $view,
            'source' => $dependency->source->toCanonical(),
            'target' => $dependency->targetLogical()->toCanonical(),
            'type' => $dependency->type->value,
        ];

        return new Finding(
            location: new Location($file, $line, precise: true),
            subject: MetricSubject::declaration($dependency->source),
            symbolPath: $dependency->sourceLogical(),
            ruleName: $this->ruleName,
            code: $this->ruleName,
            message: $messagePrefix . \sprintf(
                '%s (%s → %s, %s)%s',
                $this->describeLayers($this->edge->fromMatch->layerName, $this->edge->toMatch->layerName),
                $dependency->sourceLogical()->toString(),
                $dependency->targetLogical()->toString(),
                $dependency->type->description(),
                $this->describeMatchTrailer(),
            ),
            severity: $this->severity,
            recommendation: $this->recommendation,
            dependencyTarget: $dependency->targetLogical(),
            dependencyType: $dependency->type,
            occurrenceKey: $this->occurrence($evidence),
        );
    }

    private function describeMatchTrailer(): string
    {
        $fromMatch = $this->edge->fromMatch;
        $toMatch = $this->edge->toMatch;
        if ($fromMatch->isPlainPatternMatch() && $toMatch->isPlainPatternMatch()) {
            return '';
        }

        return \sprintf(
            ' [source matched by %s; target matched by %s]',
            $fromMatch->describeCriteria(),
            $toMatch->describeCriteria(),
        );
    }
}
