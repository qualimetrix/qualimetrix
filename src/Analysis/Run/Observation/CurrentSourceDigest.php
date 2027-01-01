<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Analysis\Run\Source\SourceStream;
use Qualimetrix\Core\Path\AbsolutePath;

/**
 * Reuse the parser's descriptor and EOF checks with the live walk sample.
 *
 * @phpstan-import-type Sample from SourceStat
 */
final readonly class CurrentSourceDigest
{
    public function __construct(private string $digest, private int $length, private bool $generated) {}

    /** @param Sample $sample */
    public function matches(array $sample, AbsolutePath $lexical): bool
    {
        $path = $sample['canonicalPath'];
        // A FIFO substituted after enumeration could block before fstat runs.
        if (SourceStat::capture($path) !== $sample) {
            return false;
        }

        return $this->compareBytes($path, $lexical, $sample) === null;
    }

    public function compare(SelectedCandidate $live): ?string
    {
        if ($live->binding === null || !$live->stillMatches()) {
            return 'unstable';
        }
        if ($live->binding['size'] !== $this->length) {
            return 'content';
        }
        return $this->compareBytes($live->input, AbsolutePath::fromString($live->input), $live->binding);
    }

    /** @param Sample $sample */
    private function compareBytes(string $input, AbsolutePath $path, array $sample): ?string
    {
        $result = SourceStream::digest($input, $path, $this->length, $stable);
        if ($result === false || $stable === null) {
            return 'unreadable';
        }
        if ($stable !== $sample) {
            return 'unstable';
        }

        return $result['digest'] === $this->digest && $result['generated'] === $this->generated ? null : 'content';
    }
}
