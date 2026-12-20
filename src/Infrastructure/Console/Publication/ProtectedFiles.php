<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Qualimetrix\Core\FileTarget\FileIdentity;

/** Original names and staged replacements remain protected together. */
final class ProtectedFiles
{
    /** @var array<int, array<int, true>> Regular files by device and inode. */
    private array $files = [];

    public function add(?FileIdentity $identity): void
    {
        if ($identity?->isRegularFile() === true) {
            $this->files[$identity->device][$identity->inode] = true;
        }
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
        return $identity?->isRegularFile() === true && isset($this->files[$identity->device][$identity->inode]);
    }
}
