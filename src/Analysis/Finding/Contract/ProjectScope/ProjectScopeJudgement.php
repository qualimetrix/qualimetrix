<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\ProjectScope;

use LogicException;

/**
 * Measured scope questions derived from one set of withholding doors.
 *
 * @qmx-threshold coupling.cbo 26 -- The roster records the measured scope verdict used by live assignment and diagnostics.
 */
final readonly class ProjectScopeJudgement
{
    /** Expanding discovery alone cannot explain why a stable required input was omitted. */
    public bool $judgesProjectOmissions;

    /**
     * @param list<ProjectScopeDoor> $namespaceWithheldBy
     * @param list<ProjectScopeDoor> $selectorsWithheldBy
     * @param list<ExcludeSelectorVerdict> $excludeSelectors
     * @param RemovedCodeNamespaces|null $removedCode null means the removed code's namespaces were not
     *                                                established, which counts as unknown: a caller that
     *                                                knows nothing was removed passes `none()`
     * @param array{declared: bool, available: array<string, bool>}|null $namespaceHeads Captured before rule execution.
     * @param array{changed: bool, covered: bool, additive?: bool} $projectSources An expanded selection can both change and cover the project.
     * @param list<string> $installedConfigurationSources the `describe()` words of each configuration
     *                                                    source established as installed by Composer
     */
    public function __construct(
        private array $namespaceWithheldBy = [],
        private array $selectorsWithheldBy = [],
        private array $excludeSelectors = [],
        private ?RemovedCodeNamespaces $removedCode = null,
        private array $installedConfigurationSources = [],
        public ?array $namespaceHeads = null,
        private array $projectSources = ['changed' => false, 'covered' => false],
    ) {
        $this->judgesProjectOmissions = !$projectSources['changed'] || ($projectSources['additive'] ?? false);
        self::assertDistinctDoors($namespaceWithheldBy);
        self::assertDistinctDoors($selectorsWithheldBy);
        self::assertSelectorDoors($selectorsWithheldBy);
        foreach ($excludeSelectors as $selector) {
            $selector->assertConsistentWith($selectorsWithheldBy);
        }
    }

    /** @param list<ProjectScopeDoor> $doors */
    private static function assertDistinctDoors(array $doors): void
    {
        if (\count($doors) !== \count(array_unique(array_map(static fn(ProjectScopeDoor $door): string => $door->value, $doors)))) {
            throw new LogicException('Project scope doors must be distinct');
        }
    }

    /** @param list<ProjectScopeDoor> $doors */
    private static function assertSelectorDoors(array $doors): void
    {
        foreach ($doors as $door) {
            if ($door !== ProjectScopeDoor::Paths && $door !== ProjectScopeDoor::UnknownUniverse) {
                throw new LogicException('Exclude selector judgement accepts only path and universe doors');
            }
        }
    }

    /** A local selection changed project inputs without proof of equivalence. */
    public function projectSourcesChanged(): bool
    {
        return $this->projectSources['changed'];
    }

    /** Also require the requested head and its exact or subtree removal proof. */
    public function judgesProjectAbsence(): bool
    {
        return $this->projectSources['covered'] && $this->judgesSelectedUniverse();
    }

    /** Even removed code outside Composer can supply an incoming edge. */
    public function judgesProjectMeasurement(): bool
    {
        return !$this->projectSourcesChanged() && $this->judgesProjectAbsence() && $this->judgesNamespaceClaims() && !$this->removedCode()->mayDeclareWithin('');
    }

    public function judgesSelectedUniverse(): bool
    {
        foreach ($this->namespaceWithheldBy as $door) {
            if ($door === ProjectScopeDoor::Paths || $door === ProjectScopeDoor::UnknownUniverse) {
                return false;
            }
        }

        return true;
    }

    public function judgesNamespaceClaims(): bool
    {
        return $this->namespaceWithheldBy === [];
    }

    /** Whether an exact namespace selector is judged: no removed code may declare it. */
    public function judgesExactNamespace(string $namespace): bool
    {
        return $this->judgesBesideRemovedCode() && !$this->removedCode()->mayDeclare($namespace);
    }

    /** Whether a namespace subtree selector is judged: no removed code may declare within it. */
    public function judgesNamespaceSubtree(string $namespace): bool
    {
        return $this->judgesBesideRemovedCode() && !$this->removedCode()->mayDeclareWithin($namespace);
    }

    /**
     * Whether literal namespace selectors are decided by what removed code
     * declares alone, so that one is judged when that code misses it.
     *
     * Only authored removal of PHP files and generated removal can be set
     * aside. Any other door or an unlistable removed directory withholds every
     * literal selector, as {@see judgesNamespaceClaims()} does. Unknown removed
     * namespaces still withhold each selector through {@see RemovedCodeNamespaces}.
     */
    public function judgesBesideRemovedCode(): bool
    {
        if ($this->namespaceWithheldBy === []) {
            return true;
        }
        foreach ($this->namespaceWithheldBy as $door) {
            if ($door !== ProjectScopeDoor::Exclude && $door !== ProjectScopeDoor::Generated) {
                return false;
            }
        }

        return !\in_array(ProjectScopeDoor::Exclude, $this->namespaceWithheldBy, true) || $this->excludeEvidenceIsPhpFilesOnly();
    }

    /** Whether what removed code declares was established in full; when not, it may declare anything. */
    public function removedCodeIsKnown(): bool
    {
        return $this->removedCode()->isKnown();
    }

    /**
     * Removed code is consulted even when no door is open: code removed
     * outside the measured universe opens none, yet still leaves the
     * namespace tree.
     */
    public function removedCode(): RemovedCodeNamespaces
    {
        return $this->removedCode ?? RemovedCodeNamespaces::unknown();
    }

    private function excludeEvidenceIsPhpFilesOnly(): bool
    {
        $phpFile = false;
        foreach ($this->excludeSelectors as $selector) {
            if ($selector->phpEvidence === null) {
                continue;
            }
            if ($selector->phpEvidence !== 'php-file') {
                return false;
            }
            $phpFile = true;
        }

        return $phpFile;
    }

    /**
     * The configuration sources established as installed by Composer, as
     * `describe()` words them: the project can neither edit nor remove what
     * only they wrote. Nothing established fails closed.
     *
     * @return list<string>
     */
    public function installedConfigurationSources(): array
    {
        return $this->installedConfigurationSources;
    }

    /** @return list<ProjectScopeDoor> */
    public function withheldBy(): array
    {
        return $this->namespaceWithheldBy;
    }

    public function judgesExcludeSelectors(): bool
    {
        return $this->selectorsWithheldBy === [];
    }

    /** @return list<ProjectScopeDoor> */
    public function selectorDoors(): array
    {
        return $this->selectorsWithheldBy;
    }

    /** @return list<ExcludeSelectorVerdict> */
    public function excludeSelectors(): array
    {
        return $this->excludeSelectors;
    }
}
