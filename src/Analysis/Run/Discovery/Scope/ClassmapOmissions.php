<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use Closure;
use Qualimetrix\Core\Path\AbsolutePath;

/** Match omissions to enclosing Composer directories by the physical parent of the entry, including links. */
final class ClassmapOmissions
{
    /** @var array<string, string> */
    private array $directories = [];
    private ?string $failure = null;

    /** @param Closure(string, string): bool $admit */
    public function __construct(private readonly Closure $admit) {}

    public function ignored(AbsolutePath $path): void
    {
        if (preg_match('/\.(?:php|inc|hh)$/iD', $path->value()) === 1) {
            $this->record(\dirname($path->value()), 'contains an uninspected source.');
        }
    }

    public function pruned(string $parent): void
    {
        $this->record($parent, 'contains a directory excluded from discovery.');
    }

    private function record(string $directory, string $reason): void
    {
        if ($this->failure !== null) {
            return;
        }
        $parent = realpath($directory);
        if ($parent === false) {
            $this->failure = 'source directory could not be resolved.';
            return;
        }
        while (!isset($this->directories[$parent])) {
            if (!($this->admit)('', $parent)) {
                $this->failure = 'source index limit reached.';
                return;
            }
            $this->directories[$parent] = $reason;
            $parent = \dirname($parent);
        }
    }

    public function problem(string $physical): ?string
    {
        return $this->failure ?? $this->directories[$physical] ?? null;
    }
}
