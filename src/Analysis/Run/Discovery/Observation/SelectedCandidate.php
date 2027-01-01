<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Discovery\Scope\DirectionSources;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateAddress;
use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Core\Path\AbsolutePath;

/**
 * The target used for deduplication comes from pass one for files and pass two for links.
 *
 * @phpstan-import-type Sample from SourceStat
 */
final readonly class SelectedCandidate
{
    /** @var Sample|null */
    public ?array $binding;
    private ?bool $sampledLink;
    public string|false $regularTarget;
    public string|false $linkTarget;

    /**
     * @param array{bool, bool} $linkFlags Observed leaf type in each pass
     * @param array{string|false, string|false} $targets Regular target in pass one, link target in pass two
     */
    public function __construct(
        public string $input,
        public string $walkName,
        public string $published,
        public array $linkFlags,
        array $targets,
        public string $decision,
    ) {
        [$this->regularTarget, $this->linkTarget] = $targets;
        $this->binding = SourceStat::capture($input);
        $this->sampledLink = SourceStat::observedLink($input);
    }

    /**
     * @param array{string, bool, string|false} $choice
     *
     * @return Sample|null
     */
    public static function firstSample(array $choice): ?array
    {
        [$input, $link, $target] = $choice;
        $sample = SourceStat::duringSelection($input, (string) $target);

        return (!$link && $target === false) || SourceStat::observedLink($input) !== $link ? null : $sample;
    }

    /**
     * @param array{string, bool, Sample}|null $first
     * @param array{string, bool, string|false} $choice
     */
    public static function sameRoute(?array $first, string $input, array $choice): bool
    {
        return $first !== null && $first[0] === $input && $first[1] === $choice[1];
    }

    /**
     * @param Sample $expected
     * @param array{string, bool, string|false} $choice
     */
    public static function matchesChoice(string $input, array $expected, array $choice): bool
    {
        return $expected['canonicalPath'] !== ''
            && SourceStat::duringSelection($input, $expected['canonicalPath']) === $expected
            && SourceStat::observedLink($input) === $choice[1];
    }

    /** @param array{string, bool, Sample} $first Both passes already agreed on the leaf type and identity. */
    public static function confirmed(AbsolutePath $root, string $walkName, string $published, array $first, string $decision): ?self
    {
        [$input, $link, $sample] = $first;
        $target = $sample['canonicalPath'];
        $row = new self($input, $walkName, $published, [$link, $link], $link ? [false, $target] : [$target, false], $decision);

        return $row->problem() === null && $row->binding === $sample && $row->publishedAsExpected($root) ? $row : null;
    }

    public function matchesDelivery(string $input, string $published): bool
    {
        return $this->input === $input && $this->published === $published;
    }

    public function winnerMatches(?string $input, ?DirectionSources $direction): bool
    {
        if ($input !== $this->input || $this->binding === null) {
            return false;
        }
        $direction?->coverage->winner($this->binding['canonicalPath']);

        return true;
    }

    /** @param Sample $sample */
    public function matchesSurvey(array $sample, ?DirectionSources $direction): bool
    {
        if ($this->binding === $sample) {
            return true;
        }
        if ($direction === null) {
            return false;
        }
        $direction->changed($this->published);

        return true;
    }

    public function confirmedRoute(AbsolutePath $project, ?DirectionSources $direction): bool
    {
        $stable = $this->stillMatches();
        if ($stable) {
            return $this->publishedAsExpected($project);
        }
        if ($direction === null || $this->decision !== 'winner' || !$this->publishedAsExpected($project)) {
            return false;
        }
        $direction->changed($this->published);

        return true;
    }

    public function publishedAsExpected(AbsolutePath $root): bool
    {
        try {
            return CandidateAddress::published($this->input, $root)->value() === $this->published;
        } catch (LogicException) {
            return false;
        }
    }

    public function problem(): ?string
    {
        if ($this->walkName !== $this->published) {
            return 'changed-publication';
        }
        if ($this->linkFlags[0] !== $this->linkFlags[1] || $this->linkFlags[1] !== $this->sampledLink) {
            return 'changed-link';
        }
        $target = $this->sampledLink ? $this->linkTarget : $this->regularTarget;
        if ($this->binding === null || $target !== $this->binding['canonicalPath']) {
            return 'changed-target';
        }

        return match ($this->decision) {
            'unreadable' => 'unreadable-header',
            'missing' => 'missing-classification',
            default => null,
        };
    }

    public function stillMatches(): bool
    {
        return $this->binding !== null && $this->sampledLink !== null
            && SourceStat::capture($this->input) === $this->binding
            && SourceStat::observedLink($this->input) === $this->sampledLink;
    }
}
