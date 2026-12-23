<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Source\GeneratedHeader;
use Qualimetrix\Analysis\Run\Source\SourceStream;
use Qualimetrix\Core\Path\AbsolutePath;

/** Reuse the parser's descriptor and EOF checks with the live walk sample. */
final readonly class CurrentSourceDigest
{
    public function __construct(private string $digest, private int $length, private bool $generated) {}

    public function compare(SelectedCandidate $live): ?string
    {
        if ($live->binding === null || !$live->stillMatches()) {
            return 'unstable';
        }
        if ($live->binding['size'] !== $this->length) {
            return 'content';
        }
        $path = AbsolutePath::fromString($live->input);
        // Request one byte past the sample to check EOF without following an indefinitely growing file.
        $limit = min($this->length, \PHP_INT_MAX - 1) + 1;
        $bytes = SourceStream::read($live->input, $path, static fn($stream) => stream_get_contents($stream, $limit), $stable);
        if ($bytes === false || $stable === null) {
            return 'unreadable';
        }
        if ($stable !== $live->binding) {
            return 'unstable';
        }

        return hash('sha256', $bytes) === $this->digest && GeneratedHeader::matches($bytes) === $this->generated ? null : 'content';
    }
}
