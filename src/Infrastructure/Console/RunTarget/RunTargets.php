<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use LogicException;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Publication\ProcessStreams;
use Qualimetrix\Infrastructure\Console\Refusal\FileTargetRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Coordinates the output, profile and log targets of one console run.
 *
 * @qmx-threshold coupling.cbo 21 -- Export reuses target judgment and the standard input protection and claim lifecycle.
 */
final class RunTargets
{
    /** @var array<string, ResolvedTarget> */
    private array $judged = [];

    private bool $reportOnStandardOutput = false;
    private readonly RunTargetClaimLifecycle $claims;
    private RunInputs $inputs;
    private bool $inSession = false;
    private bool $claimed = false;

    public function __construct(LoggerFactoryInterface $loggerFactory, private readonly OutOfMemoryHint $memoryHint)
    {
        $this->claims = new RunTargetClaimLifecycle($loggerFactory, $memoryHint);
        $this->inputs = new RunInputs();
    }

    /** @return Closure(): void */
    public function bindChannels(OutputInterface $output, RefusalPresenter $presenter, ?string $format): Closure
    {
        $initial = AnswerChannel::observe($output);
        $unbind = $this->memoryHint->bindSession($presenter, $output, $format);
        $this->inputs = new RunInputs($presenter->channels(), $output);
        $presenter->channels()->watch($initial, $this->inputs->recheck(...));
        $this->inSession = true;
        $this->claims->beginSession();

        return $unbind;
    }

    public static function judgement(string $subject, string $spelling): ResolvedTarget
    {
        try {
            return TargetAccess::inspect($spelling);
        } catch (FileTargetFailure $failure) {
            throw FileTargetRefusal::forOption($subject, $failure);
        }
    }

    public function judge(string $subject, string $spelling): void
    {
        $this->judged[$subject] = self::judgement($subject, $spelling);
        if ($subject === '--output') {
            $this->inputs->reportOn(TargetAccess::identity($this->judged[$subject]));
        }
    }

    public function reportOnStandardOutput(): void
    {
        $this->reportOnStandardOutput = true;
        $this->inputs->reportOn(null);
    }

    /** @return list<string> */
    public function exposureWarnings(): array
    {
        $warnings = [];
        foreach ($this->judged as $subject => $target) {
            foreach ($target->exposure as $exposure) {
                $warnings[] = \sprintf(
                    'File target %s (%s) passes through %s, which can be changed by %s.',
                    $target->spelling,
                    $subject,
                    $exposure->directory,
                    $exposure->changedBy,
                );
            }
        }

        return $warnings;
    }

    /** @param array<string, string> $inputs */
    public function assertSeparateFromInputs(array $inputs): void
    {
        $this->protectInputs(static fn(): null => null, $inputs);
    }

    /**
     * @param Closure(?FileIdentity): ?string $inputFileReadAs
     * @param array<string, string> $inputs
     */
    public function protectInputs(Closure $inputFileReadAs, array $inputs = []): void
    {
        $read = $this->inputs->register($inputFileReadAs);
        if ($inputs !== []) {
            $this->inputs->remember($inputs);
            $read = $this->inputs->recheck();
        }
        $this->inputs->assertAnswerAvailable($read);
        $this->inputs->assertSeparateFromInputs(TargetAccess::identities($this->judged), $inputFileReadAs);
    }

    private function protectTargets(): void
    {
        $channels = $this->inputs->snapshot();
        foreach (array_diff_key($this->judged, ['--output' => true]) as $target) {
            $identity = TargetAccess::identity($target)->physical();
            if ($target->descriptor === 1 || ($target->descriptor !== null && $identity === null) || $channels->carriesAnswer($identity)) {
                $this->inputs->channels->protectAnswer();
            }
        }
    }

    public function assertOutsideSnapshotStorage(?string $directory): void
    {
        if ($directory !== null && $this->judged !== []) {
            TargetCollisions::assertOutsideSnapshotStorage($this->judged, $directory);
        }
    }

    public function assertCacheClearSafe(string $directory): void
    {
        $this->claims->assertCacheClearSafe($this->judged, $directory);
    }

    /**
     * `$inputFileReadAs` names the file this run reads with an identity; a
     * target that is one is refused, and so is a report on standard output
     * the shell opened on one.
     *
     * @param Closure(?FileIdentity): ?string $inputFileReadAs
     */
    public function claim(Closure $inputFileReadAs): void
    {
        if ($this->claimed) {
            throw new LogicException('Targets have already been claimed.');
        }
        $this->claimed = true;
        try {
            $this->protectInputs($inputFileReadAs);
            TargetCollisions::assertBeforeClaim(
                TargetAccess::identities($this->judged),
                $this->reportOnStandardOutput ? ProcessStreams::identity(1) : null,
            );
            $this->claims->claim($this->judged, $this->reportOnStandardOutput);
            $this->protectInputs($inputFileReadAs);
            $this->protectTargets();
            $this->claims->enablePublication($this->judged, $this->reportOnStandardOutput, $this->inputs);
        } catch (Throwable $failure) {
            if (!$this->inSession) {
                $this->abandon();
            }
            throw $failure;
        }
    }

    public function write(string $subject, string $content): void
    {
        $this->writeChunks($subject, [$content]);
    }

    /** @param iterable<string> $chunks */
    public function writeChunks(string $subject, iterable $chunks): void
    {
        $this->inputs->recheck();
        // Composer can discover new inputs after claim, even when analysis fails.
        if (isset($this->judged[$subject])) {
            $this->inputs->assertSeparateFromInputs([$subject => TargetAccess::identity($this->judged[$subject])], static fn(): null => null);
        }
        $this->claims->writeChunks($subject, $chunks);
    }

    /** @param iterable<string> $chunks */
    public function writeStandardOutput(OutputInterface $output, iterable $chunks): void
    {
        if ($this->inputs->output !== null && $this->inputs->output !== $output) {
            throw new LogicException('Standard output differs from the checked session channel.');
        }
        $this->claims->writeStandardOutput($output, $chunks);
    }

    public function beginCleanup(): void
    {
        $this->claims->beginCleanup();
        $this->inputs->channels->freeze();
    }

    public function settle(): void
    {
        $this->claims->settle();
    }

    public function abandon(): void
    {
        try {
            $this->claims->abandon();
        } finally {
            $this->judged = [];
            $this->inputs = new RunInputs();
            $this->inSession = false;
            $this->claimed = false;
            $this->reportOnStandardOutput = false;
        }
    }

    public function interruptedSignal(): ?int
    {
        return $this->claims->interruptedSignal();
    }
}
