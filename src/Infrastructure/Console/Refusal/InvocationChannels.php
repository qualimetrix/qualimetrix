<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Closure;

/** The application can still report loader failures after the command has released its targets. */
final class InvocationChannels
{
    private ?AnswerChannel $committed = null;
    private ?AnswerChannel $verified = null;

    public function __construct(
        private readonly RefusalPresenter $outer,
        private ?RefusalPresenter $inner,
        private ?Closure $lookup,
        private readonly Closure $blockDiagnostics,
    ) {
        $outer->bindChannels($this->commit(...), $this->check(...));
        $inner?->bindChannels($this->commit(...), $this->check(...));
    }

    public function freeze(): void
    {
        $this->lookup = null;
    }

    public function endSession(): void
    {
        $this->freeze();
        $this->inner = null;
    }

    public function suppressEnvelope(): void
    {
        $this->outer->suppressEnvelope();
        $this->inner?->suppressEnvelope();
    }

    public function suppressDiagnostics(): void
    {
        $this->outer->suppressDiagnostics();
        $this->inner?->suppressDiagnostics();
    }

    public function reserveDiagnostics(): void
    {
        $this->outer->reserveDiagnostics();
        $this->inner?->reserveDiagnostics();
    }

    public function verified(AnswerChannel $channels): void
    {
        if ($this->lookup !== null) {
            $this->verified = $channels;
        }
        if ($this->committed !== null && $channels->touchesAnswerOf($this->committed)) {
            $this->suppressDiagnostics();
            ($this->blockDiagnostics)();
        }
    }

    public function check(AnswerChannel $channels): void
    {
        if ($this->lookup !== null) {
            ($this->lookup)($channels);
        } else {
            if ($this->verified === null || !$channels->sameAnswer($this->verified)) {
                $this->suppressEnvelope();
            }
            if ($this->verified === null || !$channels->sameDiagnostics($this->verified)) {
                $this->suppressDiagnostics();
                ($this->blockDiagnostics)();
            }
        }
        $this->verified($channels);
    }

    public function commit(AnswerChannel $channels): void
    {
        $this->suppressEnvelope();
        $this->committed ??= $channels;
        if ($channels->shared || !$channels->sameAnswer($this->committed)) {
            $this->suppressDiagnostics();
            ($this->blockDiagnostics)();
        }
    }
}
