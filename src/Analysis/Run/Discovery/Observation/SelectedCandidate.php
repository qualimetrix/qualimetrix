<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Source\SourceStat;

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
