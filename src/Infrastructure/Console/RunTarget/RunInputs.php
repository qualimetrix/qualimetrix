<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Protects known inputs before any fallible source discovery. */
final class RunInputs
{
    /** @var array<string, TargetIdentity> */
    private array $inputs = [];

    private ?Closure $document = null;
    private ?Closure $resolved = null;
    private ?TargetIdentity $report = null;
    private bool $stdout = false;

    public function __construct(
        public readonly InvocationChannels $channels = new InvocationChannels(),
        public readonly ?OutputInterface $output = null,
    ) {}

    public static function standardAnswer(InvocationChannels $channels, OutputInterface $output): self
    {
        $inputs = new self($channels, $output);
        $channels->watch($inputs->snapshot(), $inputs->recheck(...));
        $inputs->stdout = true;

        return $inputs;
    }

    public static function requireStandardAnswer(InvocationChannels $invocation, AnswerChannel $channels): void
    {
        $invocation->check($channels);
        if (!$invocation->envelopeAvailable()) {
            throw EnvironmentRefusal::aboutStandardOutput('standard output is unavailable for this answer');
        }
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function protectStandardAnswer(Closure $lookup): void
    {
        $this->assertAnswerAvailable($this->register($lookup));
    }

    /** Protect an existing report before configuration can refuse the invocation. */
    public function observeReport(mixed $spelling): void
    {
        $target = TargetAccess::observe($spelling);
        if ($target !== null) {
            $this->reportOn($target);
        }
    }

    /** @param resource $stream */
    public function checkStream(mixed $stream): AnswerChannel
    {
        $channels = AnswerChannel::observe($this->output, $stream);
        $this->assertAnswerAvailable($this->recheck($channels));

        return $channels;
    }

    public function snapshot(): AnswerChannel
    {
        return AnswerChannel::observe($this->output);
    }

    public function reportOn(?TargetIdentity $target): void
    {
        $this->stdout = $target === null;
        $this->report = $target;
        $this->channels->protectFile($target?->physical());
        $this->protectReport($this->snapshot());
    }

    private function protectReport(AnswerChannel $channels): void
    {
        if ($this->report !== null) {
            $identity = $this->report->physical();
            if ($channels->carriesDiagnostics($identity)) {
                $this->channels->blockDiagnostics();
            }
        }
        if ($this->stdout && $channels->sharedNonInteractive()) {
            $this->channels->reserveDiagnostics();
        }
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function register(Closure $lookup): ?string
    {
        $this->document ??= $lookup;
        if ($lookup !== $this->document) {
            $this->resolved = $lookup;
        }

        return $this->recheck();
    }

    public function recheck(?AnswerChannel $channels = null): ?string
    {
        $channels ??= $this->snapshot();
        $this->protectReport($channels);
        $document = $this->document;
        if ($document === null) {
            $this->channels->verified($channels);
            return null;
        }
        $this->channels->checking($channels);
        try {
            $read = $this->inspect($channels, fn(?FileIdentity $id): ?string => $this->readAs($id, $document));
            $resolved = $this->resolved;
            if ($resolved !== null) {
                $source = $this->inspect($channels, $resolved);
                $read ??= $source;
            }
        } catch (Throwable $failure) {
            // Never retry a failed lookup while presenting its refusal.
            $this->channels->freeze();
            throw $failure;
        }

        $this->channels->verified($channels);

        return $read;
    }

    public function assertAnswerAvailable(?string $read): void
    {
        if ($this->stdout && $read !== null) {
            throw EnvironmentRefusal::aboutStandardOutput(\sprintf('standard output and %s name the same input target', $read));
        }
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    private function inspect(AnswerChannel $channels, Closure $lookup): ?string
    {
        $read = $channels->answerInput($lookup);
        if ($read !== null || $channels->stdout === null) {
            $this->channels->protectAnswer();
        }
        if ($channels->diagnosticIsInput($lookup)) {
            $this->channels->blockDiagnostics();
        }

        return $read;
    }

    /** @param array<string, string> $inputs */
    public function remember(array $inputs): void
    {
        foreach ($inputs as $subject => $spelling) {
            $this->inputs[$subject] = TargetAccess::input($spelling);
        }
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    private function readAs(?FileIdentity $identity, Closure $lookup): ?string
    {
        foreach ($this->inputs as $subject => $input) {
            if (TargetCollisions::overlaps($identity, $input->physical())) {
                return $subject;
            }
        }

        return $lookup($identity);
    }

    /**
     * @param array<string, TargetIdentity> $judged
     * @param Closure(?FileIdentity): ?string $lookup
     */
    public function assertSeparateFromInputs(array $judged, Closure $lookup): void
    {
        foreach ($judged as $outputSubject => $output) {
            $read = $this->readAs($output->physical(), $lookup);
            foreach ($this->inputs as $subject => $input) {
                if ($input->path !== null && $output->path?->equals($input->path) === true) {
                    $read = $subject;
                }
            }
            if ($read !== null) {
                throw EnvironmentRefusal::aboutFile(
                    $output->spelling,
                    'use',
                    \sprintf('%s and %s name the same input target', $outputSubject, $read),
                );
            }
        }
    }
}
