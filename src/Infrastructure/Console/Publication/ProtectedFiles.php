<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;

/** Original names and staged replacements remain protected together. */
final class ProtectedFiles
{
    /** @var array<int, array<int, string|false>> Input label by device and inode; false protects only streams. */
    private array $files = [];
    private ?FileIdentity $heldReport = null;
    private bool $incomplete = false;
    private bool $inspecting = false;
    /** @var array<int, array<int, true>> Process streams that cannot be history files, by device and inode. */
    private array $unrelated = [];

    /**
     * Snapshots and their temporary siblings are created private, so a stream
     * file that others may access is not one unless its user widened the mode.
     * An empty file, such as the project lock, has no bytes to protect. Both
     * facts must be taken before this process writes to its streams.
     */
    public function __construct()
    {
        foreach ([1, 2] as $fd) {
            $stat = ProcessStreams::stat($fd);
            $identity = FileIdentity::ofRegularFile($stat ?? false);
            if ($stat !== null && $identity !== null && ($stat['size'] === 0 || ($stat['mode'] & 0077) !== 0)) {
                $this->unrelated[$identity->device][$identity->inode] = true;
            }
        }
    }

    /** A fatal interruption must leave regular channels closed during shutdown. */
    public function beginInspection(): void
    {
        $this->inspecting = true;
    }

    public function finishInspection(): void
    {
        $this->inspecting = false;
    }

    /** Unchecked regular files can alias history. Unrelated streams can still carry the refusal. */
    public function markIncomplete(): void
    {
        $this->incomplete = true;
    }

    public function add(?FileIdentity $identity): void
    {
        if ($identity?->isRegularFile() === true) {
            $this->files[$identity->device][$identity->inode] ??= false;
        }
    }

    public function observeInput(int $device, int $inode): void
    {
        $this->files[$device][$inode] = 'Composer installation input';
    }

    public function observeConfiguration(FileIdentity $identity): void
    {
        $this->files[$identity->device][$identity->inode] = 'configuration input';
    }

    public function inputName(?FileIdentity $identity): ?string
    {
        if ($identity === null) {
            return null;
        }

        $name = $this->files[$identity->device][$identity->inode] ?? false;

        return $name === false ? null : $name;
    }

    public function carriesAnswer(AnswerChannel $channels): bool
    {
        return $this->contains($channels->destination());
    }

    public function holdReport(FileIdentity $identity): void
    {
        $this->add($identity);
        // Pipes can carry a report through session cleanup. Leave terminal policy to the writer.
        if (!$identity->isCharacterDevice()) {
            $this->heldReport = $identity;
        }
    }

    public function carriesDiagnostics(AnswerChannel $channels): bool
    {
        // A bound diagnostic stream has its own destination, including in-memory embedders.
        return $channels->carriesDiagnostics($this->heldReport) || $this->contains($channels->diagnosticDestination());
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function diagnosticIsInput(AnswerChannel $channels, Closure $lookup): bool
    {
        // Native fatal output bypasses a bound diagnostic stream.
        if ($channels->diagnosticStream !== null && $lookup($channels->stderr) !== null) {
            $this->add($channels->stderr);
        }

        return $lookup($channels->diagnosticDestination()) !== null;
    }

    /** Whether an unfinished or failed inspection leaves this file unverified. */
    public function mayBeHistory(FileIdentity $identity): bool
    {
        return ($this->inspecting || $this->incomplete) && !isset($this->unrelated[$identity->device][$identity->inode]);
    }

    public function contains(?FileIdentity $identity): bool
    {
        return $identity?->isRegularFile() === true && ($this->mayBeHistory($identity) || isset($this->files[$identity->device][$identity->inode]));
    }
}
