<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use LogicException;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Core\FileTarget\Publication\NewName;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Core\FileTarget\TargetKind;
use Symfony\Component\Console\Output\OutputInterface;

/** A producer consumes its subject even if it fails before yielding. */
final class DocumentPublication
{
    private readonly int $owner;
    private bool $writing = false;
    private bool $cancelled = false;

    /**
     * @param array<string, true> $unwritten
     * @param Closure(): void $irreversible
     */
    public function __construct(
        private array $unwritten,
        private readonly ?StagedSignalGuard $signals,
        private ?Closure $irreversible,
        private readonly RunInputs $inputs,
    ) {
        $pid = getmypid();
        if ($pid === false) {
            throw new LogicException('Cannot determine the target owner.');
        }
        $this->owner = $pid;
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    private function reserve(string $subject): void
    {
        $this->checkActive();
        if ($this->writing || !isset($this->unwritten[$subject])) {
            throw new LogicException('Target is not available for publication: ' . $subject);
        }
        unset($this->unwritten[$subject]);
    }

    private function checkActive(): void
    {
        if ($this->owner !== getmypid() || $this->cancelled) {
            throw new LogicException('Publication requires a live claim in its owner process.');
        }
        $this->signals?->assertNotInterrupted();
    }

    private function markAnswer(): void
    {
        $this->irreversible?->__invoke();
        $this->irreversible = null;
    }

    public function beginStandardOutput(): void
    {
        $this->reserve('stdout');
        $this->inputs->assertAnswerAvailable($this->inputs->recheck());
        $this->markAnswer();
    }

    /** @param iterable<string> $chunks */
    public function writeStandardOutput(OutputInterface $output, iterable $chunks): void
    {
        $this->reserve('stdout');
        $this->writeStream('stdout', $chunks, static fn(string $bytes) => StandardOutput::write($output, $bytes));
    }

    /** @param iterable<string> $chunks */
    public function writeChunks(string $subject, iterable $chunks, PreparedTarget|HeldTarget $target): void
    {
        if ($subject === 'stdout' || $subject === '--log-file') {
            throw new LogicException('Expected a named document target.');
        }
        $this->reserve($subject);
        if ($target instanceof HeldTarget) {
            $this->writeStream($subject, $chunks, $target->write(...));

            return;
        }

        $prepared = $target;
        $this->writing = true;
        try {
            $prepared->publishChunks(
                $this->checkedChunks($chunks),
                null,
                $prepared->target()->kind === TargetKind::Absent ? NewName::Exclusive : NewName::LastWriterWins,
                $this->checkActive(...),
            );
        } finally {
            $this->writing = false;
            if ($subject === '--output' && $prepared->publicationState() !== 'pending') {
                $this->markAnswer();
            }
        }
    }

    /**
     * @param iterable<string> $chunks
     * @param Closure(string): void $write
     */
    private function writeStream(string $subject, iterable $chunks, Closure $write): void
    {
        $this->writing = true;
        $pending = $subject === '--output' || $subject === 'stdout';
        try {
            foreach ($this->checkedChunks($chunks) as $chunk) {
                if ($subject === 'stdout') {
                    $this->inputs->assertAnswerAvailable($this->inputs->recheck());
                }
                if ($pending) {
                    $this->markAnswer();
                    $pending = false;
                }
                $write($chunk);
            }
            if ($pending) {
                $this->markAnswer();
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
