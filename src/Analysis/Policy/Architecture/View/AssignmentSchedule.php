<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use WeakReference;

/** One prepared view set's first reads. Invalid observations never interrupt judgement. */
final class AssignmentSchedule
{
    private const int READY = 0;
    private const int QUERY = 1;
    private const int QUERIED = 2;
    private const int EDGES = 3;
    private const int CLASSES = 4;
    private const int ASSEMBLY = 5;
    private const int COMPLETE = 6;
    private const int CLOSED = 7;

    /** @var WeakReference<ProjectScopeJudgement> */
    private readonly WeakReference $scope;
    private int $phase = self::READY;
    private bool $queried = false;
    private ?RuleExecutionIdentity $identity = null;
    private int $reserved = 0;
    /** @var list<\Qualimetrix\Core\Symbol\SymbolPath> */
    private array $paths = [];

    private function __clone() {}

    public function __construct(ProjectScopeJudgement $scope, private readonly int $limit)
    {
        $this->scope = WeakReference::create($scope);
    }

    public function beginQuery(ProjectScopeJudgement $scope): void
    {
        if ($this->scope->get() !== $scope) {
            $this->abort();
        }
        $this->advance(self::READY, self::QUERY);
    }

    public function measured(ProjectScopeJudgement $scope): bool
    {
        return $this->scope->get() === $scope;
    }

    public function endQuery(): void
    {
        $this->advance(self::QUERY, self::QUERIED);
        $this->queried = $this->phase === self::QUERIED;
    }

    public function beginEvidence(ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?self
    {
        if ($identity === null || $this->scope->get() !== $scope) {
            $this->abort();

            return null;
        }
        $this->advance($this->queried ? self::QUERIED : self::READY, self::EDGES);
        if ($this->phase !== self::EDGES) {
            return null;
        }
        $this->identity = $identity;

        return $this;
    }

    public function beginClasses(): void
    {
        $this->advance(self::EDGES, self::CLASSES);
    }

    public function reservePath(): bool
    {
        if ($this->phase !== self::CLASSES || $this->reserved >= $this->limit) {
            $this->abort();

            return false;
        }
        ++$this->reserved;

        return true;
    }

    /** @param array<int, \Qualimetrix\Core\Symbol\SymbolPath> $paths */
    public function endClasses(array $paths): void
    {
        $this->advance(self::CLASSES, self::ASSEMBLY);
        if ($this->phase !== self::ASSEMBLY || \count($paths) !== $this->reserved || !array_is_list($paths)) {
            $this->abort();

            return;
        }
        $this->paths = $paths;
    }

    public function endEvidence(): void
    {
        $this->advance(self::ASSEMBLY, self::COMPLETE);
    }

    private function advance(int $expected, int $next): void
    {
        if ($this->phase !== $expected) {
            $this->abort();

            return;
        }
        $this->phase = $next;
    }

    /** @return array{queried: bool, paths: list<\Qualimetrix\Core\Symbol\SymbolPath>|null}|null */
    public function finish(ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?array
    {
        try {
            if ($identity === null || $this->scope->get() !== $scope) {
                return null;
            }

            return match ($this->phase) {
                self::READY, self::QUERIED => ['queried' => $this->queried, 'paths' => null],
                self::COMPLETE => $this->identity === $identity ? ['queried' => $this->queried, 'paths' => $this->paths] : null,
                default => null,
            };
        } finally {
            $this->abort();
        }
    }

    public function abort(): void
    {
        $this->phase = self::CLOSED;
        $this->paths = [];
        $this->identity = null;
    }
}
