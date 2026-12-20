<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\Glyphs;

use Closure;
use Qualimetrix\Reporting\Formatter\Prose\GlyphMode;
use Qualimetrix\Reporting\Formatter\Prose\ProseText;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;

final class GlyphConsoleSection extends ConsoleSectionOutput
{
    /** @param resource $stream
     * @param array<int, ConsoleSectionOutput> $sections
     *
     * @param-out array<ConsoleSectionOutput> $sections
     *
     * @param Closure(): GlyphMode $mode
     * @param Closure(?int=): bool $permitted
     *
     * @qmx-ignore code-smell.boolean-argument — Symfony's native section constructor requires the decoration flag.
     */
    public function __construct(
        $stream,
        array &$sections,
        int $verbosity,
        bool $decorated,
        OutputFormatterInterface $formatter,
        private readonly Closure $mode,
        private readonly Closure $permitted,
    ) {
        parent::__construct($stream, $sections, $verbosity, $decorated, $formatter);
    }

    public function isDecorated(): bool
    {
        // Symfony 8.2 checks decoration before writing progress OSC bytes directly to getStream().
        return ($this->permitted)() && parent::isDecorated();
    }

    public function setMaxHeight(int $maxHeight): void
    {
        if (($this->permitted)()) {
            parent::setMaxHeight($maxHeight);
        }
    }

    public function clear(?int $lines = null): void
    {
        if (($this->permitted)()) {
            parent::clear($lines);
        }
    }

    /** @param string|iterable<mixed> $message */
    public function overwrite(string|iterable $message): void
    {
        if (($this->permitted)()) {
            parent::overwrite($message);
        }
    }

    /** @qmx-ignore code-smell.boolean-argument — Overrides Symfony's required output signature. */
    protected function doWrite(string $message, bool $newline): void
    {
        // Symfony has already applied verbosity before calling doWrite.
        if (($this->permitted)(self::VERBOSITY_QUIET)) {
            parent::doWrite(ProseText::publish($message, ($this->mode)())->body, $newline);
        }
    }
}
