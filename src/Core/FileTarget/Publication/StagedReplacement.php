<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use Closure;
use LogicException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;

/** A private document whose final name is chosen after its writer closes. */
final class StagedReplacement
{
    private readonly FileReplacement $replacement;
    private bool $released = false;
    private bool $renameStarted = false;
    private ?string $linked = null;

    private function __construct(private readonly TemporarySibling $temporary)
    {
        $this->replacement = new FileReplacement($temporary);
    }

    private function __clone() {}

    public static function create(AbsolutePath $directory): self
    {
        ReplacementDestination::assertPhysicalDirectory($directory);

        return new self(TemporarySibling::create($directory));
    }

    public static function createReserved(AbsolutePath $directory, FileIdentity $expectedParent, string $leaf): self
    {
        $creation = ReplacementDestination::reservation($directory, $expectedParent, $leaf);

        return new self(TemporarySibling::createReserved($creation));
    }

    public function identity(): FileIdentity
    {
        if ($this->temporary->reservation === null) {
            throw new LogicException('Only a reserved stage exposes its identity');
        }

        return $this->replacement->siblingIdentity();
    }

    public function abandon(): void
    {
        $reservation = $this->temporary->reservation;
        if ($reservation === null) {
            throw new LogicException('Only a reserved stage can be abandoned');
        }
        if ($reservation->pid !== getmypid()) {
            $this->temporary->discard();

            return;
        }
        if ($this->released) {
            return;
        }
        $this->released = true;
        $reservation->close($this->temporary->takeHandle());
    }

    /** @param iterable<string> $chunks */
    public function seal(iterable $chunks): void
    {
        $this->replacement->seal($chunks);
    }

    /** @param Closure(): void $checkCancellation */
    public function publishNew(ResolvedTarget $target, Closure $checkCancellation): void
    {
        $this->replacement->publishSealed($target, TargetKind::Absent, $checkCancellation);
        $this->linked = $target->spelling;
    }

    /** @param Closure(): void $checkCancellation */
    public function replaceExisting(ResolvedTarget $target, Closure $checkCancellation): void
    {
        $this->replacement->publishSealed($target, TargetKind::Regular, function () use ($checkCancellation): void {
            $checkCancellation();
            // Even a reported failure cannot restore removal rights at a reused source address.
            $this->renameStarted = true;
        });
    }

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string
    {
        return $this->replacement->publicationState();
    }

    public function discard(): void
    {
        $reservation = $this->temporary->reservation;
        if ($reservation === null || $reservation->pid !== getmypid()) {
            $this->temporary->discard();

            return;
        }
        if ($this->renameStarted) {
            $this->abandon();

            return;
        }
        if ($this->released) {
            return;
        }
        $this->released = true;
        $reservation->removeAndClose($this->temporary->takeHandle(), $this->linked);
    }
}
