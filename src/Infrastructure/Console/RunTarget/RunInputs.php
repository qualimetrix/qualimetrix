<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Console\Refusal\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\OutOfMemoryHint;
use Symfony\Component\Console\Output\OutputInterface;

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
        private readonly OutOfMemoryHint $channels,
        public readonly ?OutputInterface $output = null,
    ) {}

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

    public function commitStandardOutput(AnswerChannel $channels): void
    {
        $this->channels->channels()?->commit($channels);
    }

    public function snapshot(): AnswerChannel
    {
        return AnswerChannel::observe($this->output);
    }

    public function reportOn(?TargetIdentity $target): void
    {
        $this->stdout = $target === null;
        $this->report = $target;
        $this->protectReport($this->snapshot());
    }

    private function protectReport(AnswerChannel $channels): void
    {
        if ($this->report !== null) {
            $identity = TargetCollisions::identityOf($this->report);
            if ($channels->carriesDiagnostics($identity)) {
                $this->channels->suppressDiagnostics();
            }
            if ($this->report->descriptor === null && $identity?->isRegularFile() === true && $channels->carriesAnswer($identity)) {
                $this->channels->suppressEnvelope();
            }
        }
        if ($this->stdout && $channels->sharedNonInteractive()) {
            $this->channels->channels()?->reserveDiagnostics();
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
            $this->channels->channels()?->verified($channels);
            return null;
        }
        $read = $this->inspect($channels, fn(?FileIdentity $id): ?string => $this->readAs($id, $document));
        $resolved = $this->resolved;
        if ($resolved !== null) {
            // A newly redirected regular stream can trigger the first source walk.
            // Never retry a failed walk while presenting its refusal.
            $this->resolved = null;
            $source = $this->inspect($channels, $resolved);
            $this->resolved = $resolved;
            $read ??= $source;
        }

        $this->channels->channels()?->verified($channels);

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
            $this->channels->suppressEnvelope();
        }
        if ($channels->diagnosticIsInput($lookup)) {
            $this->channels->suppressDiagnostics();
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
            if (TargetCollisions::overlaps($identity, TargetCollisions::identityOf($input))) {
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
            $read = $this->readAs(TargetCollisions::identityOf($output), $lookup);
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
