<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Base;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use RuntimeException;

/** One ordered cat-file exchange. Only the current payload is assembled. */
final class BlobBatch
{
    private const int HEADER_LIMIT = 128;
    private const int PAYLOAD_LIMIT = 16_777_216;

    /** @var array<string, array{BlobVersion, SourceVersionInterface}> */
    private array $pending = [];
    private string $header = '';
    private ?int $remaining = null;
    private string $payload = '';

    /** @param array<string, SourceVersionInterface> $versions */
    public function __construct(array $versions)
    {
        foreach ($versions as $path => $version) {
            $blob = $version instanceof BlobVersion ? $version : new BlobVersion($version->key());
            $this->pending[$path] = [$blob, $version];
        }
    }

    public function input(): string
    {
        $input = '';
        foreach ($this->pending as [$blob]) {
            $input .= $blob->key() . "\n";
        }

        return $input;
    }

    /** @param Closure(string, string): void $accept */
    public function push(string $chunk, Closure $accept): void
    {
        $offset = 0;
        while (isset($chunk[$offset])) {
            $path = key($this->pending) ?? throw new RuntimeException('Unexpected Git batch output.');
            [$blob, $version] = $this->pending[$path];
            if ($this->remaining === null) {
                $offset = $this->readHeader($chunk, $offset, $blob);
                continue;
            }

            if ($this->remaining > 0) {
                $count = min($this->remaining, \strlen($chunk) - $offset);
                $this->payload .= substr($chunk, $offset, $count);
                $this->remaining -= $count;
                $offset += $count;
                continue;
            }

            $this->complete($chunk[$offset++], $blob, $version);
            $accept($path, $this->payload);
            $this->payload = '';
            $this->remaining = null;
            next($this->pending);
        }
    }

    public function finish(): void
    {
        if (key($this->pending) !== null) {
            throw new RuntimeException('Incomplete Git batch output.');
        }
    }

    private function readHeader(string $chunk, int $offset, BlobVersion $blob): int
    {
        $end = strpos($chunk, "\n", $offset);
        $length = ($end === false ? \strlen($chunk) : $end) - $offset;
        if (\strlen($this->header) + $length >= self::HEADER_LIMIT) {
            throw new RuntimeException('Git batch header exceeds its limit.');
        }
        $this->header .= substr($chunk, $offset, $length);
        if ($end === false) {
            return \strlen($chunk);
        }

        if (preg_match('/\A([0-9a-f]+) blob (0|[1-9][0-9]*)\z/', $this->header, $match) !== 1 || $match[1] !== $blob->key()) {
            throw new RuntimeException('Invalid Git blob header.');
        }
        $size = (int) $match[2];
        if ($size > self::PAYLOAD_LIMIT) {
            throw new RuntimeException('Git blob exceeds its size limit.');
        }
        $this->header = '';
        $this->remaining = $size;

        return $end + 1;
    }

    private function complete(string $terminator, BlobVersion $blob, SourceVersionInterface $version): void
    {
        if ($terminator !== "\n" || !$blob->matches($this->payload)) {
            throw new RuntimeException('Invalid Git blob payload.');
        }
        if ($version !== $blob && !$version->matches($this->payload)) {
            throw new RuntimeException('Previous source version mismatch.');
        }
    }
}
