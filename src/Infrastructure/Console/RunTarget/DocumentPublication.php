<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use LogicException;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Core\FileTarget\Publication\NewName;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Symfony\Component\Console\Output\OutputInterface;

/** A producer consumes its subject even if it fails before yielding. */
final class DocumentPublication
{
    private readonly int $owner;
    private bool $writing = false;
    private bool $cancelled = false;

    /**
     * @param array<string, string> $unwritten Original target spellings by option.
     */
    public function __construct(
        private array $unwritten,
        private readonly ?StagedSignalGuard $signals,
        private readonly RunInputs $inputs,
        private readonly ClaimedTargets $targets,
    ) {
        $pid = getmypid();
        if ($pid === false) {
            throw new LogicException('Cannot determine the target owner.');
        }
        $this->owner = $pid;
        if (isset($unwritten['--output'])) {
            $report = $targets->document('--output');
            if ($report instanceof HeldTarget) {
                $inputs->holdReport($report->identity());
            }
        }
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    private function reserve(string $subject): string
    {
        $this->checkActive();
        if ($this->writing || !isset($this->unwritten[$subject])) {
            throw new LogicException('Target is not available for publication: ' . $subject);
        }
        $spelling = $this->unwritten[$subject];
        unset($this->unwritten[$subject]);

        return $spelling;
    }

    private function checkActive(): void
    {
        if ($this->owner !== getmypid() || $this->cancelled) {
            throw new LogicException('Publication requires a live claim in its owner process.');
        }
        $this->signals?->assertNotInterrupted();
    }

    /** @param resource|null $stream */
    private function beforeStandardWrite(mixed $stream): void
    {
        if ($stream === null) {
            $channels = $this->inputs->snapshot();
            $this->inputs->assertAnswerAvailable($this->inputs->recheck($channels));
        } else {
            $channels = $this->inputs->checkStream($stream);
            $subject = $this->targets->collidingSubject($channels->streamIdentity() ?? throw EnvironmentRefusal::aboutStandardOutput('cannot inspect the report stream'));
            if ($subject !== null) {
                throw EnvironmentRefusal::aboutStandardOutput($subject . ' and standard output name the same output target');
            }
        }
        $this->checkActive();
        $this->inputs->channels->commit($channels);
    }

    /** @param iterable<string> $chunks */
    public function writeStandardOutput(OutputInterface $output, iterable $chunks): void
    {
        $this->writeStream('stdout', $this->reserve('stdout'), $chunks, $output);
    }

    /** @param iterable<string> $chunks */
    public function writeChunks(string $subject, iterable $chunks, PreparedTarget|HeldTarget $target): void
    {
        if ($subject === 'stdout' || $subject === '--log-file') {
            throw new LogicException('Expected a named document target.');
        }
        $spelling = $this->reserve($subject);
        if ($target instanceof HeldTarget) {
            $this->writeStream($subject, $spelling, $chunks, $target);

            return;
        }

        $prepared = $target;
        if ($subject === '--output') {
            $this->inputs->channels->protectFile($prepared->siblingIdentity());
        }
        $this->writing = true;
        try {
            $prepared->publishChunks(
                $this->checkedChunks($chunks),
                null,
                $prepared->target()->kind === TargetKind::Absent ? NewName::Exclusive : NewName::LastWriterWins,
                function () use ($subject, $spelling, $prepared): void {
                    $this->checkActive();
                    $this->inputs->assertWritable($subject, $spelling, $prepared->target()->identity);
                },
            );
        } finally {
            $this->writing = false;
            if ($subject === '--output' && $prepared->publicationState() !== 'pending') {
                $this->inputs->channels->commit();
            }
        }
    }

    /** @param iterable<string> $chunks */
    private function writeStream(string $subject, string $spelling, iterable $chunks, HeldTarget|OutputInterface $target): void
    {
        $this->writing = true;
        try {
            foreach ($this->checkedChunks($chunks) as $chunk) {
                if ($target instanceof OutputInterface) {
                    StandardOutput::write($target, $chunk, $this->beforeStandardWrite(...));

                    continue;
                }
                $this->inputs->assertWritable($subject, $spelling, $target->identity());
                if ($subject === '--output') {
                    $this->inputs->channels->commit();
                }
                $target->write($chunk);
            }
            if ($subject === 'stdout' && !$this->inputs->channels->started) {
                $this->beforeStandardWrite(null);
            } elseif ($subject === '--output') {
                $this->inputs->channels->commit();
            }
        } finally {
            $this->writing = false;
        }
    }

    /**
     * @param iterable<string> $chunks
     *
     * @return iterable<string>
     */
    private function checkedChunks(iterable $chunks): iterable
    {
        foreach ($chunks as $chunk) {
            $this->checkActive();
            if ($chunk !== '') {
                yield $chunk;
            }
        }
        $this->checkActive();
    }
}
