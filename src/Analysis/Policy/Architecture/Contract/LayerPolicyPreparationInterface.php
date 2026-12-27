<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;

interface LayerPolicyPreparationInterface
{
    /** @param iterable<\Qualimetrix\Core\Symbol\SymbolPath> $classUniverse */
    public function prepare(DependencyGraphInterface $graph, iterable $classUniverse): object;

    /** Clears prepared run state without traversing the class universe. */
    public function reset(): object;

    public function isConfigured(): bool;

    public function hasEncapsulation(): bool;

    /** Only the exact generation returned by prepare or reset can be observed. */
    public function isCurrentBinding(object $binding): bool;

    public function startAssignmentSchedule(object $binding, ProjectScopeJudgement $scope, int $limit): bool;

    /** @return array{queried: bool, paths: list<\Qualimetrix\Core\Symbol\SymbolPath>|null}|null */
    public function finishAssignmentSchedule(object $binding, ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?array;

    public function notJudgedWarning(ProjectScopeJudgement $scope): ?string;
}
