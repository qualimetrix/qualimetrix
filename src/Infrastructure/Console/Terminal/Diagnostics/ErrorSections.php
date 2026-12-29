<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\Diagnostics;

use Closure;
use LogicException;
use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\Terminal\Glyphs\GlyphConsoleSection;
use Qualimetrix\Infrastructure\Console\Terminal\Glyphs\GlyphOutput;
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
    public private(set) InvocationChannels $invocation;
    private ?OutputInterface $output = null;
    private int $boundGeneration = 0;
    private int $generation = 0;

    /** @param Closure(): GlyphMode $glyphMode */
    public function __construct(private readonly Closure $glyphMode)
    {
        $this->invocation = new InvocationChannels();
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
        $this->output = null;
        $this->diagnostics = new NullOutput();
        $this->sectionable = null;
        $this->progress = null;
    }

    public function bindInvocation(InvocationChannels $channels): void
    {
        $this->reset();
        $this->invocation = $channels;
    }

    /**
     * @param (Closure(AnswerChannel): bool)|null $accept
     *
     * @return Closure(?int=): bool
     */
    private function permission(?Closure $accept = null): Closure
    {
        $generation = $this->generation;
        $epoch = $this->invocation->generation;

        return function (?int $writeOptions = null) use ($generation, $epoch, $accept): bool {
            if ($generation !== $this->generation || $epoch !== $this->invocation->generation || !$this->invocation->diagnosticsAllowed()) {
                return false;
            }
            $bound = $this->boundTo;
            if ($bound === null || $this->output === null) {
                return $this->invocation->fallbackAllowed();
            }
            $current = AnswerChannel::observe($this->output);
            $this->invocation->check($current);

            return ($accept === null || $accept($current)) && $this->permitCurrent($current, $bound, $writeOptions);
        };
    }

    private function permitCurrent(AnswerChannel $current, AnswerChannel $bound, ?int $writeOptions): bool
    {
        if (!$current->sameDiagnostics($bound) || !$this->invocation->diagnosticsAllowed()) {
            return false;
        }
        if ($current->shared && $writeOptions !== null && $this->visible($writeOptions)) {
            // A named report can still succeed, but a JSON refusal would follow prose.
            $this->invocation->protectAnswer();
        }
        return $bound->error !== null || $this->invocation->fallbackAllowed();
    }

    private function visible(int $options): bool
    {
        $mask = OutputInterface::VERBOSITY_QUIET | OutputInterface::VERBOSITY_NORMAL | OutputInterface::VERBOSITY_VERBOSE
            | OutputInterface::VERBOSITY_VERY_VERBOSE | OutputInterface::VERBOSITY_DEBUG;
        $verbosity = $options & $mask;
        return ($verbosity === 0 ? OutputInterface::VERBOSITY_NORMAL : $verbosity) <= $this->diagnostics->getVerbosity();
    }

    public function writer(OutputInterface $output): OutputInterface
    {
        $this->bind($output);
        return $this->currentWriter();
    }

    /** Even prose reports must stay free of a joined status line. */
    public function writeSeparate(OutputInterface $output, string $message): void
    {
        $this->bind($output);
        if ($this->hasWriter()) {
            $permission = $this->permission(static fn(AnswerChannel $current): bool => !$current->shared);
            (new GlyphOutput($this->diagnostics, $this->glyphMode, $permission))->writeln($message);
        }
    }

    public function currentWriter(): OutputInterface
    {
        return $this->hasWriter() ? new GlyphOutput($this->diagnostics, $this->glyphMode, $this->permission()) : $this->diagnostics;
    }

    private function hasWriter(): bool
    {
        return !$this->diagnostics instanceof NullOutput;
    }

    public function boundWriter(OutputInterface $fallback): OutputInterface
    {
        if ($this->hasWriter() || !$this->invocation->fallbackAllowed()) {
            return $this->currentWriter();
        }

        return new GlyphOutput($fallback, $this->glyphMode, $this->permission());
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
        $this->invocation->check($channels);
        if (!$this->invocation->diagnosticsAllowed()) {
            $this->reset();
            return;
        }
        if ($this->boundGeneration === $this->invocation->generation && $this->boundTo !== null && $channels->sameDiagnostics($this->boundTo)) {
            return;
        }
        $this->reset();
        $this->boundGeneration = $this->invocation->generation;
        $this->output = $output;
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
            $this->permission(),
        );
    }
}
