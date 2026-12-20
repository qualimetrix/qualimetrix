<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\Diagnostics;

use Closure;
use Qualimetrix\Infrastructure\Console\Terminal\Glyphs\GlyphConsoleSection;
use Qualimetrix\Reporting\Formatter\Prose\GlyphMode;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/** Owns the shared section list so diagnostics and progress redraw one error stream. */
final class ErrorSections
{
    /** @var array<int, ConsoleSectionOutput> */
    private array $sections = [];
    private ?OutputInterface $boundTo = null;
    private OutputInterface $diagnostics;
    private ?StreamOutput $sectionable = null;
    private ?ConsoleSectionOutput $progress = null;
    private bool $blocked = false;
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
            $this->separateOnly = false;
        }
    }

    public function block(): void
    {
        $this->blocked = true;
        $this->reset();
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
        if ($this->hasWriter() || $this->blocked || $this->separateOnly) {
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
        $this->recheck?->__invoke();
        if ($this->blocked || $this->boundTo === $output) {
            return;
        }
        $this->reset();
        $this->boundTo = $output;
        if (!$output instanceof ConsoleOutputInterface) {
            $this->sectionable = null;
            $this->diagnostics = new NullOutput();
            return;
        }
        $error = $output->getErrorOutput();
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
            $error->getStream(),
            $this->sections,
            $error->getVerbosity(),
            $error->isDecorated(),
            $error->getFormatter(),
            $this->glyphMode,
        );
    }
}
