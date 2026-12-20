<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/** A fresh physical snapshot of the process and embedder channels. */
final readonly class AnswerChannel
{
    private ?FileIdentity $answer;
    private ?FileIdentity $diagnostic;
    private bool $shared;

    public function __construct(?OutputInterface $output, public ?FileIdentity $stdout, private ?FileIdentity $stderr)
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : null;
        $this->answer = self::identity($output);
        $this->diagnostic = self::identity($error);
        $this->shared = $error !== null && (
            $error === $output
            || ($error instanceof StreamOutput && $output instanceof StreamOutput && $error->getStream() === $output->getStream())
            || ($this->answer !== null && $this->diagnostic !== null && $this->diagnostic->sameAs($this->answer))
        );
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
        return $identity !== null && ($this->stdout?->sameAs($identity) === true || $this->answer?->sameAs($identity) === true);
    }

    public function carriesDiagnostics(?FileIdentity $identity): bool
    {
        return $identity !== null && ($this->stderr?->sameAs($identity) === true || $this->diagnostic?->sameAs($identity) === true);
    }

    public function sharedNonInteractive(): bool
    {
        return $this->shared && !(\defined('STDOUT') && \is_resource(\STDOUT) && stream_isatty(\STDOUT));
    }

    private static function identity(?OutputInterface $output): ?FileIdentity
    {
        if (!$output instanceof StreamOutput || !\is_resource($output->getStream())) {
            return null;
        }
        $stream = $output->getStream();
        if (\in_array(stream_get_meta_data($stream)['stream_type'], ['MEMORY', 'TEMP'], true)) {
            return null;
        }
        $stat = fstat($stream);

        return $stat === false ? null : FileIdentity::fromStat($stat);
    }

    public static function merged(?OutputInterface $output): bool
    {
        return $output instanceof ConsoleOutputInterface && (new self($output, null, null))->shared;
    }
}
