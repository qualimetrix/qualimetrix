<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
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
        $result = SourceStream::digest($live->input, $path, $this->length, $stable);
        if ($result === false || $stable === null) {
            return 'unreadable';
        }
        if ($stable !== $live->binding) {
            return 'unstable';
        }

        return $result['digest'] === $this->digest && $result['generated'] === $this->generated ? null : 'content';
    }
}
