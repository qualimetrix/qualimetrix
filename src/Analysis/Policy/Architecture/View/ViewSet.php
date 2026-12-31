<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use InvalidArgumentException;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeOccurrence;

/**
 * Ordered partitions of the same declaration universe.
 *
 * @qmx-threshold coupling.cbo 22 -- Reach and layer readers use one prepared generation for the same class universe and observation schedule.
 */
final class ViewSet
{
    public const int DEFAULT_MAX_EXPANDED_LAYERS = 500;
    public const int DEFAULT_MAX_REACH_WORK = 100_000_000;
    public const int DEFAULT_MAX_REACH_OUTPUT_BYTES = 67_108_864;

    /** @var array<string, ViewDefinition> */
    private readonly array $byName;
    private ?AssignmentSchedule $schedule = null;
    /** @var array{queried:bool,paths:list<\Qualimetrix\Core\Symbol\SymbolPath>|null}|null */
    private ?array $finished = null;

    private function __clone() {}

    public function startSchedule(ProjectScopeJudgement $scope, int $limit): bool
    {
        if ($this->schedule !== null || $limit < 1) {
            $this->abortSchedule();

            return false;
        }
        $this->schedule = new AssignmentSchedule($scope, $limit);

        return true;
    }

    /** @return array{queried: bool, paths: list<\Qualimetrix\Core\Symbol\SymbolPath>|null}|null */
    public function finishSchedule(ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?array
    {
        return $this->finished = $this->schedule?->finish($scope, $identity);
    }

    /** @param array{prepared:bool,queried:bool,paths:list<\Qualimetrix\Core\Symbol\SymbolPath>|null} $schedule */
    public function accepts(ProjectScopeJudgement $scope, array $schedule): bool
    {
        return $this->schedule?->measured($scope) === true
            && $this->finished === ['queried' => $schedule['queried'], 'paths' => $schedule['paths']]
            && ($schedule['paths'] === null) === ($this->byName === []);
    }

    public function abortSchedule(): void
    {
        $this->finished = null;
        $this->schedule?->abort();
    }

    /** @internal For the physical evidence walk only, never a memo hit. */
    public function beginEvidence(ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?AssignmentSchedule
    {
        return $this->schedule?->beginEvidence($scope, $identity);
    }

    /**
     * @param list<ViewDefinition> $views
     * @param list<MembershipSpec> $entryPoints
     */
    public function __construct(
        array $views,
        public readonly int $maxExpandedLayers = self::DEFAULT_MAX_EXPANDED_LAYERS,
        public readonly array $entryPoints = [],
        public readonly int $maxReachWork = self::DEFAULT_MAX_REACH_WORK,
        public readonly int $maxReachOutputBytes = self::DEFAULT_MAX_REACH_OUTPUT_BYTES,
        public readonly ?ClassSet $classes = null,
    ) {
        $byName = [];
        foreach ($views as $view) {
            if (isset($byName[$view->name()])) {
                throw new InvalidArgumentException('Duplicate architecture view: ' . $view->name());
            }
            $byName[$view->name()] = $view;
        }
        $this->byName = $byName;
    }

    /** @return list<ViewDefinition> */
    public function all(): array
    {
        return array_values($this->byName);
    }

    public function count(): int
    {
        return \count($this->byName);
    }

    public function get(string $name): ViewDefinition
    {
        return $this->byName[$name] ?? throw new InvalidArgumentException('Unknown architecture view: ' . $name);
    }

    /** @return array<string,array{entries:list<LayerDefinition|TemplateLayerDefinition>,path:string}> */
    public function expansionInputs(): array
    {
        return array_map(static fn(ViewDefinition $view): array => [
            'entries' => $view->entries(),
            'path' => $view->sectionPath('layers'),
        ], $this->byName);
    }

    /** All prepared registries share the same type index and project scope. */
    public function unmatchedTypes(ProjectScopeJudgement $scope): ?UnmatchedTypeJudgement
    {
        $schedule = $this->schedule;
        $schedule?->beginQuery($scope);
        $judgement = $this->queryTypes($scope);
        $schedule?->endQuery();

        return $judgement;
    }

    private function queryTypes(ProjectScopeJudgement $scope): ?UnmatchedTypeJudgement
    {
        $views = $this->all();
        if ($views === []) {
            return null;
        }

        $types = array_merge(...array_map(static fn(ViewDefinition $view): array => UnmatchedTypeOccurrence::declared($view->entries), $views));

        $registry = $views[0]->registry();
        $contexts = $registry->contextFactory;
        if ($contexts->work !== null) {
            // KnownTypes can ask the builtin registry once per distinct spelling.
            foreach ($types as $type) {
                $contexts->work->bytes(\strlen($type->fqn));
            }
        }

        return $registry->knownTypes()->unmatched($types, $scope);
    }
}
