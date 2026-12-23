<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Qualimetrix\Core\FileTarget\FileIdentity;

/** Original names and staged replacements remain protected together. */
final class ProtectedFiles
{
    /** @var array<int, array<int, bool>> Regular files by device and inode; true also forbids named writes. */
    private array $files = [];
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

    public function observeInput(FileIdentity $identity): void
    {
        $this->files[$identity->device][$identity->inode] = true;
    }

    public function isObservedInput(?FileIdentity $identity): bool
    {
        return $identity !== null && ($this->files[$identity->device][$identity->inode] ?? false);
    }

    public function carriesAnswer(AnswerChannel $channels): bool
    {
        return $this->contains($channels->destination());
    }

    public function carriesDiagnostics(AnswerChannel $channels): bool
    {
        return $this->contains($channels->stderr) || $this->contains($channels->diagnostic);
    }

    private function contains(?FileIdentity $identity): bool
    {
        return $identity?->isRegularFile() === true && ($this->inspecting || $this->incomplete || isset($this->files[$identity->device][$identity->inode]));
    }
}
