<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;

/** One answer, across the command, target cleanup, loader and shutdown. */
final class InvocationChannels
{
    private readonly int|false $owner;
    public private(set) ?AnswerChannel $committed = null;
    private ?AnswerChannel $verified = null;
    private ?AnswerChannel $checking = null;
    private ?Closure $lookup = null;
    public readonly ProtectedFiles $protectedFiles;
    private bool $prohibited = false;
    private bool $separate = false;
    private bool $blocked = false;
    private bool $reserved = false;
    private bool $reservationClosed = false;
    public private(set) bool $started = false;
    public private(set) int $generation = 0;
    /** Raw request, then the bound option, then the resolved report format. */
    public ?string $format = null;

    public function __construct()
    {
        $this->owner = getmypid();
        $this->protectedFiles = new ProtectedFiles();
    }

    public function local(): bool
    {
        return $this->owner === getmypid();
    }

    public function watch(AnswerChannel $initial, Closure $lookup): void
    {
        $this->lookup = $lookup;
        $this->verified = $initial;
    }

    public function freeze(): void
    {
        $this->lookup = null;
        // Shutdown may interrupt the source walk before either file was cleared.
        // An embedder's memory stream is independent of the host's redirected fd.
        if ($this->checking !== null) {
            $this->protectFile($this->checking->stderr);
            if ($this->checking->answer?->isRegularFile() === true) {
                $this->protectAnswer();
            }
            if ($this->checking->diagnostic?->isRegularFile() === true) {
                $this->blockDiagnostics();
            }
        }
    }

    public function checking(AnswerChannel $channels): void
    {
        $this->checking = $channels;
    }

    public function protectFile(?FileIdentity $identity): void
    {
        $this->protectedFiles->add($identity);
    }

    public function verified(AnswerChannel $channels): void
    {
        if ($this->protectedFiles->carriesAnswer($channels)) {
            $this->protectAnswer();
        }
        if ($this->protectedFiles->carriesDiagnostics($channels)) {
            $this->blockDiagnostics();
        }
        if ($this->lookup !== null) {
            $this->verified = $channels;
            $this->checking = null;
        }
        if ($this->committed !== null && $channels->touchesAnswerOf($this->committed)) {
            $this->blockDiagnostics();
        }
    }

    public function check(AnswerChannel $channels): void
    {
        if ($this->lookup !== null) {
            ($this->lookup)($channels);
            return;
        }
        if ($this->verified !== null) {
            if (!$channels->sameAnswer($this->verified)) {
                $this->protectAnswer();
            }
            if (!$channels->sameDiagnostics($this->verified)) {
                $this->blockDiagnostics();
            }
        }
        $this->verified($channels);
    }

    public function protectAnswer(): void
    {
        $this->prohibited = true;
        $this->requireSeparateWriter();
    }

    /** A secondary diagnostic must leave the dominant failure's envelope intact. */
    public function reserveEnvelope(AnswerChannel $channels): void
    {
        $this->requireSeparateWriter();
        if ($channels->shared) {
            $this->blockDiagnostics();
        }
    }

    public function envelopeAvailable(): bool
    {
        return !$this->prohibited && !$this->started && $this->local();
    }

    /** A file replacement counts at the syscall boundary, even on an uncertain outcome. */
    public function commit(?AnswerChannel $channels = null): void
    {
        $this->started = true;
        if ($channels === null) {
            $this->requireSeparateWriter();
            return;
        }
        $this->reserveEnvelope($channels);
        $this->committed ??= $channels;
        if (!$channels->sameAnswer($this->committed)) {
            throw EnvironmentRefusal::aboutStandardOutput('the report stream changed during publication');
        }
    }

    public function blockDiagnostics(): void
    {
        $this->blocked = true;
    }

    public function reserveDiagnostics(): void
    {
        if (!$this->reservationClosed && !$this->reserved) {
            $this->reserved = true;
            ++$this->generation;
        }
    }

    public function allowTextDiagnostics(): void
    {
        $this->reservationClosed = true;
        $this->reserved = false;
    }

    public function beginTerminalFailure(): void
    {
        // A blocked secondary message leaves the dominant failure's envelope free.
        if ($this->reserved && !$this->blocked) {
            $this->protectAnswer();
        }
        $this->allowTextDiagnostics();
    }

    public function requireSeparateWriter(): void
    {
        $this->separate = true;
    }

    public function diagnosticsAllowed(): bool
    {
        return $this->local() && !$this->blocked && !$this->reserved;
    }

    public function fallbackAllowed(): bool
    {
        return !$this->separate && $this->diagnosticsAllowed();
    }
}
