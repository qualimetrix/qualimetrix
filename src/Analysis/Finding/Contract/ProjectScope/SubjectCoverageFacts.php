<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\ProjectScope;

use Qualimetrix\Analysis\Finding\Contract\ValueReach;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** One indexed answer to whether this run could have observed a subject. */
final readonly class SubjectCoverageFacts
{
    /** @param array<string, true> $analyzed
     * @param array<string, true> $failed
     * @param array<string, true> $channelGaps
     * @param array<string, array<string, true>> $fileGaps
     * @param array<string, array<string, true>> $withheld
     */
    private function __construct(
        private ProjectScopeJudgement $scope,
        private array $analyzed,
        private array $failed,
        private array $channelGaps = [],
        private array $fileGaps = [],
        private array $withheld = [],
    ) {}

    /** @param list<RelativePath> $analyzedFiles
     * @param list<RelativePath> $failedFiles
     */
    public static function fromMeasured(ProjectScopeJudgement $scope, array $analyzedFiles, array $failedFiles): self
    {
        $analyzed = [];
        $failed = [];
        foreach ($analyzedFiles as $file) {
            $analyzed[$file->value()] = true;
        }
        foreach ($failedFiles as $file) {
            $failed[$file->value()] = true;
        }

        return new self($scope, $analyzed, $failed);
    }

    public function withChannelGap(string $channel): self
    {
        return new self($this->scope, $this->analyzed, $this->failed, $this->channelGaps + [$channel => true], $this->fileGaps, $this->withheld);
    }

    /** @param list<RelativePath> $files */
    public function withFileGaps(string $channel, array $files): self
    {
        if ($files === []) {
            return $this;
        }
        $gaps = $this->fileGaps;
        foreach ($files as $file) {
            $gaps[$channel][$file->value()] = true;
        }
        return new self($this->scope, $this->analyzed, $this->failed, $this->channelGaps, $gaps, $this->withheld);
    }

    /** @param list<array{channel:string, occurrence:string, ...}> $values */
    public function withWithheldValues(array $values): self
    {
        if ($values === []) {
            return $this;
        }
        $withheld = $this->withheld;
        foreach ($values as $value) {
            $withheld[$value['channel']][$value['occurrence']] = true;
        }
        return new self($this->scope, $this->analyzed, $this->failed, $this->channelGaps, $this->fileGaps, $withheld);
    }

    public function withheldValue(string $channel, ?string $occurrence): bool
    {
        return $occurrence !== null && isset($this->withheld[$channel][$occurrence]);
    }

    public function withGapsFrom(self $other): self
    {
        $gaps = $this->fileGaps;
        foreach ($other->fileGaps as $channel => $files) {
            $gaps[$channel] = ($gaps[$channel] ?? []) + $files;
        }
        return new self($this->scope, $this->analyzed, $this->failed, $this->channelGaps + $other->channelGaps, $gaps, array_replace_recursive($this->withheld, $other->withheld));
    }

    /** Evidence only; callers still check producer activity and subject coverage. */
    public function canProveAbsence(string $channel, ?RelativePath $file = null): bool
    {
        if (isset($this->channelGaps[$channel])) {
            return false;
        }
        return $file === null ? !isset($this->fileGaps[$channel]) : !isset($this->fileGaps[$channel][$file->value()]);
    }

    public function hasChannelWideGaps(): bool
    {
        return $this->channelGaps !== [];
    }

    public function hasEvidenceGaps(): bool
    {
        return $this->channelGaps !== [] || $this->fileGaps !== [];
    }

    /** @return list<string> */
    public function incompleteChannels(): array
    {
        return array_keys($this->channelGaps + $this->fileGaps);
    }

    public function covers(ValueReach $reach, SymbolLevel $level, SubjectCoverageObservation $observation): bool
    {
        $nonlocalLevel = \in_array($level, [SymbolLevel::Namespace_, SymbolLevel::Project], true);
        if ($observation->kind === 'verified-absent-file') {
            return !$nonlocalLevel && $observation->file !== null;
        }
        if ($nonlocalLevel) {
            return $this->scope->judgesNamespaceClaims() && $this->failed === [];
        }
        if ($reach === ValueReach::Members && $observation->kind === 'analyzed-file') {
            return $observation->file !== null && isset($this->analyzed[$observation->file->value()]);
        }

        return $this->scope->judgesSelectedUniverse() && $this->failed === [];
    }

    public function analyzed(RelativePath $file): bool
    {
        return isset($this->analyzed[$file->value()]);
    }
}
