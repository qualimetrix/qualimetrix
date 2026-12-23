<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\CacheLifecycle;

use Closure;
use Qualimetrix\Infrastructure\Cache\CacheClearOutcome;
use Qualimetrix\Infrastructure\Cache\CacheFactory;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;

final class CacheRunLifecycle
{
    private bool $runFinished = false;

    public function __construct(private readonly CacheFactory $cacheFactory) {}

    public function reset(): void
    {
        $this->runFinished = false;
        $this->cacheFactory->resetConfiguration();
    }

    public function clearCacheIfRequested(InputInterface $input): bool
    {
        if (!$input->hasOption('clear-cache') || $input->getOption('clear-cache') !== true) {
            return false;
        }

        $outcome = $this->cacheFactory->clear();
        if ($outcome === null) {
            return false;
        }
        self::refuseIncompleteCacheClear($outcome);

        return true;
    }

    /** @param Closure(string): void $assertSafe */
    public function clearForCheck(InputInterface $input, ?string $astDirectory, Closure $assertSafe): bool
    {
        if (!$input->hasOption('clear-cache') || $input->getOption('clear-cache') !== true) {
            return false;
        }
        if ($astDirectory !== null) {
            $assertSafe($astDirectory);
        }
        $directory = CommandLineSpelling::option($input, 'cache-dir');
        try {
            $snapshots = SnapshotLocation::prepareClear($directory);
        } catch (RuntimeException $failure) {
            throw EnvironmentRefusal::aboutDirectory($directory ?? 'default', 'inspect snapshot cache in', $failure->getMessage());
        }
        if ($snapshots->cache->value() !== $astDirectory) {
            $assertSafe($snapshots->cache->value());
        }
        if (!$this->clearCacheIfRequested($input)) {
            return false;
        }
        self::refuseIncompleteCacheClear($snapshots->clear(time()));

        return true;
    }

    public function finishRun(): void
    {
        if ($this->runFinished) {
            return;
        }
        $this->runFinished = true;
        $this->cacheFactory->reportDiscardedEntries();
    }

    private static function refuseIncompleteCacheClear(CacheClearOutcome $outcome): void
    {
        if ($outcome->complete) {
            return;
        }

        throw EnvironmentRefusal::aboutDirectory(
            $outcome->directory,
            'clear cache in',
            $outcome->reason ?? 'unknown reason',
        );
    }
}
