<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\Diagnostics;

use Closure;
use LogicException;
use Qualimetrix\Infrastructure\Console\Refusal\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Terminal\Glyphs\GlyphConsoleSection;
use Qualimetrix\Reporting\Formatter\Prose\GlyphMode;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/** Owns the shared section list so diagnostics and progress redraw one error stream. */
final class ErrorSections
{
    /** @var array<int, ConsoleSectionOutput> */
    private array $sections = [];
    private ?AnswerChannel $boundTo = null;
    private OutputInterface $diagnostics;
    private ?StreamOutput $sectionable = null;
    private ?ConsoleSectionOutput $progress = null;
    private bool $blocked = false;
    private bool $reserved = false;
    private bool $terminal = false;
    private bool $separateOnly = false;
    private int $generation = 0;
    private ?Closure $recheck = null;

    /** @param Closure(): GlyphMode $glyphMode */
    public function __construct(private readonly Closure $glyphMode)
    {
        $this->diagnostics = new NullOutput();
    }

    public function reset(): void
    {
        ++$this->generation;
        foreach ($this->sections as $section) {
            // A retained ProgressBar can still call clear() after teardown.
            $section->setVerbosity(OutputInterface::VERBOSITY_SILENT);
            $section->setFormatter((new NullOutput())->getFormatter());
        }
        $this->sections = [];
        $this->boundTo = null;
        $this->diagnostics = new NullOutput();
        $this->sectionable = null;
        $this->progress = null;
    }

    public function beginInvocation(?Closure $recheck): void
    {
        $this->recheck = $recheck;
        if ($recheck === null) {
            $this->blocked = false;
            $this->reserved = false;
            $this->terminal = false;
            $this->separateOnly = false;
        }
    }

    public function block(): void
    {
        $this->blocked = true;
        $this->reset();
    }

    public function reserveForAnswer(): void
    {
        if (!$this->terminal && !$this->reserved) {
            $this->reserved = true;
            $this->reset();
        }
    }

    public function beginTerminalFailure(): void
    {
        $this->terminal = true;
        $this->reserved = false;
    }

    public function requireSeparateWriter(): void
    {
        $this->separateOnly = true;
    }

    /** @return Closure(): bool */
    public function permission(): Closure
    {
        $generation = $this->generation;
        $independent = $this->hasWriter();

        return fn(): bool => $generation === $this->generation && !$this->blocked && ($independent || !$this->separateOnly);
    }

    public function writer(OutputInterface $output): OutputInterface
    {
        $this->bind($output);
        return $this->diagnostics;
    }

    public function currentWriter(): OutputInterface
    {
        return $this->diagnostics;
    }

    public function hasWriter(): bool
    {
        return !$this->diagnostics instanceof NullOutput;
    }

    public function boundWriter(OutputInterface $fallback): OutputInterface
    {
        if ($this->hasWriter() || $this->blocked || $this->reserved || $this->separateOnly) {
            return $this->diagnostics;
        }

        return $fallback;
    }

    public function progressSection(OutputInterface $output): ?ConsoleSectionOutput
    {
        $this->bind($output);
        if ($this->sectionable === null) {
            return null;
        }
        return $this->progress ??= $this->sectionOn($this->sectionable);
    }

    public function stopProgress(): void
    {
        $this->progress?->clear();
        $this->progress = null;
    }

    private function bind(OutputInterface $output): void
    {
        $channels = AnswerChannel::observe($output);
        $this->recheck?->__invoke($channels);
        if ($this->blocked || $this->reserved || ($this->boundTo !== null && $channels->sameDiagnostics($this->boundTo))) {
            return;
        }
        $this->reset();
        $this->boundTo = $channels;
        $error = $channels->error;
        if ($error === null) {
            return;
        }
        if (!$error instanceof StreamOutput || $error instanceof ConsoleSectionOutput) {
            $this->sectionable = null;
            $this->diagnostics = $error;
            return;
        }
        $this->sectionable = $error;
        $this->diagnostics = $this->sectionOn($error);
    }

    private function sectionOn(StreamOutput $error): ConsoleSectionOutput
    {
        return new GlyphConsoleSection(
            $this->boundTo->diagnosticStream ?? throw new LogicException('Missing diagnostic stream.'),
            $this->sections,
            $error->getVerbosity(),
            $error->isDecorated(),
            $error->getFormatter(),
            $this->glyphMode,
        );
    }
}
