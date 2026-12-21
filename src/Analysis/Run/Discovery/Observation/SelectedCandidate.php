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
    /**
     * @param array{bool, bool} $linkFlags Observed leaf type in each pass
     * @param Sample|null $binding
     */
    public function __construct(
        public string $input,
        public string $walkName,
        public string $published,
        public array $linkFlags,
        public string|false $target,
        public string $decision,
        public ?array $binding,
    ) {}

    public function problem(): ?string
    {
        if ($this->walkName !== $this->published) {
            return 'changed-publication';
        }
        if ($this->linkFlags[0] !== $this->linkFlags[1] || $this->linkFlags[1] !== is_link($this->input)) {
            return 'changed-link';
        }
        if ($this->binding === null || $this->target !== $this->binding['canonicalPath']) {
            return 'changed-target';
        }

        return match ($this->decision) {
            'unreadable' => 'unreadable-header',
            'missing' => 'missing-classification',
            default => null,
        };
    }
}
