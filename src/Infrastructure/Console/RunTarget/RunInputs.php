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
    private TargetIdentity|FileIdentity|null $report = null;
    private bool $stdout = false;

    public function __construct(
        public readonly InvocationChannels $channels = new InvocationChannels(),
        public readonly ?OutputInterface $output = null,
        private readonly bool $reserveDiagnostics = true,
    ) {}

    public static function standardAnswer(InvocationChannels $channels, OutputInterface $output, string $format): self
    {
        $inputs = new self($channels, $output, $format === 'json');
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

    public function holdReport(FileIdentity $identity): void
    {
        // The descriptor number can be recycled while the duplicate stays open.
        $this->report = $identity;
        $this->channels->protectedFiles->holdReport($identity);
    }

    private function protectReport(AnswerChannel $channels): void
    {
        if ($this->report !== null) {
            $identity = $this->report instanceof TargetIdentity ? $this->report->physical() : $this->report;
            if ($channels->carriesDiagnostics($identity)) {
                $this->channels->blockDiagnostics();
            }
        }
        if ($this->stdout && $this->reserveDiagnostics && $channels->shared) {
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
                // Retain document restrictions before discovery can fail or exhaust memory.
                $source = $this->inspect($channels, $resolved);
                $read ??= $source;
            }
            $read ??= $channels->answerInput($this->channels->protectedFiles->inputName(...));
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
        if ($this->channels->protectedFiles->diagnosticIsInput($channels, $lookup)) {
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

    public function assertWritable(string $subject, string $spelling, ?FileIdentity $identity): void
    {
        $input = $this->channels->protectedFiles->inputName($identity);
        if ($input !== null) {
            throw EnvironmentRefusal::aboutFile($spelling, 'write', $subject . ' and ' . $input . ' name the same input target');
        }
    }

    /**
     * @param array<string, TargetIdentity> $judged
     * @param Closure(?FileIdentity): ?string $lookup
     */
    public function assertSeparateFromInputs(array $judged, Closure $lookup): void
    {
        foreach ($judged as $outputSubject => $output) {
            $identity = $output->physical();
            $read = $this->readAs($identity, $lookup) ?? $this->channels->protectedFiles->inputName($identity);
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
