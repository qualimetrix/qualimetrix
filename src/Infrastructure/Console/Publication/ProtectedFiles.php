<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Qualimetrix\Core\FileTarget\FileIdentity;

/** Original names and staged replacements remain protected together. */
final class ProtectedFiles
{
    /** @var array<int, array<int, true>> Regular files by device and inode. */
    private array $files = [];
    private bool $incomplete = false;

    /** Unchecked regular files can alias inputs. Pipes and terminals can still carry the refusal. */
    public function markIncomplete(): void
    {
        $this->incomplete = true;
    }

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
        return $identity?->isRegularFile() === true && ($this->incomplete || isset($this->files[$identity->device][$identity->inode]));
    }
}
