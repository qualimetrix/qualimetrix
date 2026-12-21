<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Publication;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/** A fresh physical snapshot of the process and embedder channels. */
final readonly class AnswerChannel
{
    public ?FileIdentity $answer;
    public ?FileIdentity $diagnostic;
    public bool $shared;
    public ?OutputInterface $error;
    /** @var resource|null */
    public mixed $answerStream;
    /** @var resource|null */
    public mixed $diagnosticStream;

    /** @param resource|null $borrowed */
    public function __construct(?OutputInterface $output, public ?FileIdentity $stdout, public ?FileIdentity $stderr, mixed $borrowed = null)
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : null;
        $this->error = $error;
        $this->answerStream = $borrowed ?? self::stream($output);
        $this->diagnosticStream = $error === $output ? $this->answerStream : self::stream($error);
        $this->answer = self::identity($this->answerStream);
        $this->diagnostic = self::identity($this->diagnosticStream);
        $this->shared = $error !== null && !$this->interactive() && (
            $error === $output
            || ($this->answerStream !== null && $this->diagnosticStream === $this->answerStream)
            || self::matches($this->answer, $this->diagnostic)
        );
    }

    public function touchesAnswerOf(self $previous): bool
    {
        return !$previous->interactive() && (($previous->answerStream !== null && $this->diagnosticStream === $previous->answerStream)
            || $this->carriesDiagnostics($previous->answer));
    }

    public function streamIdentity(): ?FileIdentity
    {
        if ($this->answer !== null) {
            return $this->answer;
        }
        $stat = \is_resource($this->answerStream) ? fstat($this->answerStream) : false;
        return $stat === false ? null : FileIdentity::fromStat($stat);
    }

    /** @param resource|null $borrowed */
    public static function observe(?OutputInterface $output, mixed $borrowed = null): self
    {
        return new self($output, ProcessStreams::identity(1), ProcessStreams::identity(2), $borrowed);
    }

    public function sameAnswer(self $previous): bool
    {
        return $previous->answerStream === $this->answerStream && self::sameIdentity($previous->answer, $this->answer)
            && self::sameIdentity($previous->stdout, $this->stdout);
    }

    public function sameDiagnostics(self $previous): bool
    {
        return $this->error === $previous->error && $this->diagnosticStream === $previous->diagnosticStream
            && self::sameIdentity($this->diagnostic, $previous->diagnostic)
            && self::sameIdentity($this->stderr, $previous->stderr);
    }

    private static function sameIdentity(?FileIdentity $left, ?FileIdentity $right): bool
    {
        return $left === null || $right === null ? $left === $right : $left->sameAs($right);
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function answerInput(Closure $lookup): ?string
    {
        return $lookup($this->stdout) ?? $lookup($this->answer);
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function diagnosticIsInput(Closure $lookup): bool
    {
        return $lookup($this->stderr) !== null || $lookup($this->diagnostic) !== null;
    }

    public function carriesAnswer(?FileIdentity $identity): bool
    {
        return self::matches($identity, $this->destination());
    }

    public function destination(): ?FileIdentity
    {
        return $this->answerStream === null ? $this->stdout : $this->answer;
    }

    public function carriesDiagnostics(?FileIdentity $identity): bool
    {
        return self::matches($identity, $this->stderr) || self::matches($identity, $this->diagnostic);
    }

    private static function matches(?FileIdentity $identity, ?FileIdentity $candidate): bool
    {
        return $identity !== null && $candidate?->sameAs($identity) === true;
    }

    private function interactive(): bool
    {
        return \is_resource($this->answerStream) && stream_isatty($this->answerStream);
    }

    /** @return resource|null */
    private static function stream(?OutputInterface $output): mixed
    {
        $stream = $output instanceof StreamOutput ? $output->getStream() : null;

        return \is_resource($stream) ? $stream : null;
    }

    /** @param resource|null $stream */
    private static function identity(mixed $stream): ?FileIdentity
    {
        if ($stream === null || \in_array(stream_get_meta_data($stream)['stream_type'], ['MEMORY', 'TEMP'], true)) {
            return null;
        }
        $stat = fstat($stream);

        return $stat === false ? null : FileIdentity::fromStat($stat);
    }

}
