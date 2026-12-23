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

    /** A fatal interruption must leave regular channels closed during shutdown. */
    public function beginInspection(): void
    {
        $this->inspecting = true;
    }

    public function finishInspection(): void
    {
        $this->inspecting = false;
    }

    /** Unchecked regular files can alias inputs. Pipes and terminals can still carry the refusal. */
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

    public function contains(?FileIdentity $identity): bool
    {
        return $identity?->isRegularFile() === true && ($this->inspecting || $this->incomplete || isset($this->files[$identity->device][$identity->inode]));
    }
}
