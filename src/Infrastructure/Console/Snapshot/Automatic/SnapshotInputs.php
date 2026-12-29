<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Automatic;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;

/** Snapshot aliases are protected even when this invocation will not publish. */
final class SnapshotInputs
{
    /** @var array<int,array<int,true>> */
    private array $history = [];
    public readonly ?ProjectFilesInterface $files;
    private readonly ?string $storageDirectory;
    private readonly ?SnapshotFailure $unavailable;
    public readonly ?string $conflict;
    public readonly bool $requested;

    /** @param Closure(Closure(): void): (Closure(): void) $registerExhaustion */
    public function __construct(InputInterface $input, private readonly InvocationChannels $channels, Closure $registerExhaustion)
    {
        // Even extracting the override can fail for embedded command inputs.
        $channels->protectedFiles->beginInspection();
        $directory = CommandLineSpelling::option($input, 'cache-dir');
        $storage = null;
        try {
            if ($directory !== null && (trim($directory) === '' || str_contains($directory, "\0"))) {
                throw new InvalidArgumentException('Cannot inspect the snapshot cache.');
            }
            $storage = SnapshotLocation::storageDirectory($directory)->value();
            $protect = function (FileIdentity $identity) use ($channels): void {
                $channels->protectFile($identity);
                $this->history[$identity->device][$identity->inode] = true;
            };
            $this->files = $input->hasOption('clear-cache') && $input->getOption('clear-cache') === true
                ? SnapshotLocation::openForClear($directory, $protect, $registerExhaustion)
                : SnapshotLocation::open($directory, $protect, $registerExhaustion);
            $channels->protectedFiles->finishInspection();
        } catch (RuntimeException|InvalidArgumentException) {
            if (SnapshotLocation::isDefined($directory)) {
                $channels->protectedFiles->markIncomplete();
            } else {
                $channels->protectedFiles->finishInspection();
            }
            $this->files = null;
        }
        $this->storageDirectory = $storage;
        // Export also inspects history, but has no check publication flag.
        $this->requested = $input->hasOption('snapshot') && $input->getOption('snapshot') === true;
        $this->conflict = $this->conflict($input);
        $this->unavailable = $this->driverFailure();
    }

    /** Installed hooks pass their staged paths explicitly. */
    private function conflict(InputInterface $input): ?string
    {
        return match (true) {
            !$this->requested => null,
            $input->getOption('no-snapshot') === true => '--no-snapshot',
            $input->getArgument('paths') !== [] => 'positional paths',
            $input->getOption('report') !== null => '--report',
            $input->getOption('report-strict') === true => '--report-strict',
            $input->getOption('baseline') !== null => '--baseline',
            default => null,
        };
    }

    private function driverFailure(): ?SnapshotFailure
    {
        if (!$this->requested || $this->conflict !== null) {
            return null;
        }
        try {
            SnapshotLocation::requireSQLite();
        } catch (RuntimeException $error) {
            // Skip observation, but let input and report validation take precedence.
            return new SnapshotFailure($error->getMessage(), previous: $error);
        }

        return null;
    }

    public function canObserve(): bool
    {
        return $this->requested && $this->conflict === null && $this->unavailable === null && $this->files !== null;
    }

    /**
     * @param Closure(?string): void $reserve
     * @param Closure(?FileIdentity): ?string $lookup
     *
     * @return Closure(?FileIdentity): ?string
     */
    public function beforeClaim(Closure $reserve, Closure $lookup): Closure
    {
        $reserve($this->storageDirectory);
        if ($this->unavailable !== null) {
            throw $this->unavailable;
        }

        return $this->including($lookup);
    }

    /**
     * The channel guard covers diagnostics. The input lookup also covers held
     * report, profile and log targets before claim and again after claim.
     *
     * @param Closure(?FileIdentity): ?string $lookup
     *
     * @return Closure(?FileIdentity): ?string
     */
    public function including(Closure $lookup): Closure
    {
        return function (?FileIdentity $identity) use ($lookup): ?string {
            if ($identity?->isRegularFile() === true) {
                if ($this->files === null && $this->channels->protectedFiles->mayBeHistory($identity)) {
                    return 'unverified snapshot history';
                }
                if (isset($this->history[$identity->device][$identity->inode])) {
                    return 'snapshot history';
                }
            }

            return $lookup($identity);
        };
    }
}
