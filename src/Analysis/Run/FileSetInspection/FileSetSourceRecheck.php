<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\FileSetInspection;

use Closure;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;

/** An independent read supplying line positions can only revoke attribution. */
final class FileSetSourceRecheck
{
    /** @var array<string, string> */
    private array $remaining = [];

    /**
     * @param array<string, SourceVersionInterface> $expected
     * @param array<string, MatchedSourceVersion> $matches
     */
    public static function begin(array $expected, array $matches): ?self
    {
        return $matches === [] ? null : new self($expected, $matches);
    }

    /**
     * @param array<string, SourceVersionInterface> $expected
     * @param array<string, MatchedSourceVersion> $matches
     */
    public function __construct(private readonly array $expected, array $matches)
    {
        foreach ($matches as $path => $match) {
            if ($match->lineCompatible && isset($expected[$path]) && $expected[$path]->key() === $match->key) {
                $this->remaining[$path] = $match->key;
            }
        }
    }

    /** @return Closure(string, string): void */
    public function observer(): Closure
    {
        return $this->observe(...);
    }

    public function observe(string $path, string $bytes): void
    {
        if (isset($this->remaining[$path]) && !$this->expected[$path]->matches($bytes)) {
            $this->discard($path);
        }
    }

    public function discard(string $path): void
    {
        unset($this->remaining[$path]);
    }

    /** @return array<string, string> */
    public function remaining(): array
    {
        return $this->remaining;
    }
}
