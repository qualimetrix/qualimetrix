<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;

/** Reconcile alternate leaf spellings only for admitted run directories. */
final class DirectoryCaseCoverage
{
    /** @var array<string, array<string, true>> */
    private array $targets = [];

    /** @var array<string, array{string, string, FileIdentity}> */
    private array $visits = [];

    /**
     * @param iterable<string> $targets
     * @param Closure(string): bool $admitted
     */
    public function __construct(iterable $targets, private readonly Closure $admitted)
    {
        foreach ($targets as $target) {
            $this->targets[self::key($target)][$target] = true;
        }
    }

    private static function key(string $path): string
    {
        // Keep the entire parent route exact. Folding only selects candidates.
        return \dirname($path) . '/' . strtolower(basename($path));
    }

    /** @return array<string, FileIdentity> */
    public function before(string $zone, string $directory): array
    {
        if ($zone !== 'run') {
            return [];
        }
        $candidates = $this->targets[self::key($directory)] ?? [];
        unset($candidates[$directory]);
        if ($candidates === []) {
            return [];
        }
        $identity = self::identity($directory);
        if ($identity === null) {
            return [];
        }
        $matches = [];
        foreach ($candidates as $target => $_) {
            if (self::identity($target)?->sameAs($identity) === true && ($this->admitted)($target)) {
                $matches[$target] = $identity;
            }
        }

        return $matches;
    }

    /** @param array<string, FileIdentity> $matches */
    public function completed(string $input, string $directory, array $matches): void
    {
        foreach ($matches as $target => $identity) {
            $this->visits[$target] = [$input, $directory, $identity];
        }
    }

    public function confirms(string $target): bool
    {
        if (!isset($this->visits[$target])) {
            return false;
        }
        [$input, $directory, $identity] = $this->visits[$target];

        if (self::identity($directory)?->sameAs($identity) === true && self::identity($target)?->sameAs($identity) === true) {
            [$route, $warning] = NativeCall::attempt(static fn() => realpath($input));
            if ($warning === null && $route === $directory) {
                return true;
            }
        }
        // A later probe cannot restore a route already observed to have changed.
        unset($this->visits[$target]);

        return false;
    }

    /** @return iterable<string> */
    public function confirmed(): iterable
    {
        foreach ($this->visits as $target => $_) {
            if ($this->confirms($target)) {
                yield $target;
            }
        }
    }

    private static function identity(string $path): ?FileIdentity
    {
        clearstatcache(true);
        [[$physical, $stat], $warning] = NativeCall::attempt(static fn(): array => [realpath($path), lstat($path)]);
        if ($warning !== null || $physical !== $path || $stat === false) {
            return null;
        }
        $identity = FileIdentity::fromStat($stat);

        return $identity->type === 0040000 && $identity->device !== 0 && $identity->inode !== 0 ? $identity : null;
    }
}
