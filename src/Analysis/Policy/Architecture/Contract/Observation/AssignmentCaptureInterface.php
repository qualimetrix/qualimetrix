<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Core\Symbol\SymbolPath;

interface AssignmentCaptureInterface
{
    public function usesInstall(ExternalSupertypeSourceInterface $source): bool;

    public function usesConfiguration(ResolvedArchitecturePolicyInterface $resolved): bool;

    /**
     * @param array{prepared:bool,queried:bool,paths:list<SymbolPath>|null} $schedule
     *
     * @throws ExternalAnswerUnavailable
     */
    public function captureAssignments(
        object $binding,
        DependencyGraphInterface $graph,
        ExternalSupertypeSourceInterface $source,
        ProjectScopeJudgement $scope,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
    ): ?AssignmentEvidence;
}
