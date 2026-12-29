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
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;

/** Snapshot aliases are protected even when this invocation will not publish. */
final class SnapshotInputs
{
    /** @var array<int,array<int,true>> */
    private array $history = [];
    public readonly ?ProjectFilesInterface $files;
    private readonly ?string $storageDirectory;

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
