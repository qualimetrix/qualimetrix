<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

/**
 * The lines of a page that agents read: `llms:skip` blocks are left out and
 * `llms-only` blocks are unfolded. Markers inside fenced code are examples.
 *
 * Anchors are assigned before anything is left out, because the website numbers
 * repeated headings over the whole page. Blocks are resolved on the whole page
 * too: a skip block usually begins in one section and ends in the next.
 */
final readonly class CompactPage
{
    private const string SKIP_BEGIN = '/^\s*<!--\s*llms:skip-begin\s*-->\s*$/';
    private const string SKIP_END = '/^\s*<!--\s*llms:skip-end\s*-->\s*$/';
    private const string ONLY_BEGIN = '/^\s*<!--\s*llms-only\s*$/';
    private const string ONLY_END = '/^\s*-->\s*$/';
    private const string ANY_MARKER = '/<!--\s*llms(?::skip|-only)|^\s*-->\s*$/';
    /** The renderer drops a comment by its line, so the rest of a longer one would reach agents. */
    private const string LONG_COMMENT = '/<!--(?!.*-->)/';

    /**
     * @param list<PageLine> $lines
     * @param list<string> $anchors of all headings of the page, in order, left out or not
     */
    private function __construct(
        public array $lines,
        public array $anchors,
    ) {}

    /** @throws MalformedPage when the markers or the fences of code do not pair up */
    public static function fromSource(string $source): self
    {
        $lines = self::annotated($source);
        $kept = [];
        for ($index = 0; isset($lines[$index]); ++$index) {
            $line = $lines[$index];
            if ($line->matches(self::SKIP_BEGIN)) {
                $index = self::endOfSkip($lines, $index);
                $kept[] = new PageLine('');
            } elseif ($line->matches(self::ONLY_BEGIN)) {
                $end = self::endOfOnly($lines, $index);
                $kept = [...$kept, ...\array_slice($lines, $index + 1, $end - $index - 1)];
                $index = $end;
            } elseif ($line->matches(self::ANY_MARKER)) {
                throw MalformedPage::at($index + 1, 'a marker that opens no block, or shares its line with text');
            } elseif (!$line->inCode && preg_match(self::LONG_COMMENT, LinkSyntax::withoutCode($line->text)) === 1) {
                throw MalformedPage::at($index + 1, 'a comment has to fit on one line');
            } else {
                $kept[] = $line;
            }
        }

        return new self($kept, array_values(array_filter(array_column($lines, 'anchor'), is_string(...))));
    }

    /** @param list<PageLine> $lines */
    private static function endOfSkip(array $lines, int $begin): int
    {
        for ($index = $begin + 1; isset($lines[$index]); ++$index) {
            if ($lines[$index]->matches(self::SKIP_END)) {
                return $index;
            }
            if ($lines[$index]->matches(self::ANY_MARKER)) {
                throw MalformedPage::at($index + 1, \sprintf('a marker inside the llms:skip block opened at line %d', $begin + 1));
            }
        }

        throw MalformedPage::at($begin + 1, 'the block opened here is never closed');
    }

    /**
     * On the website the block is an HTML comment: it ends at the first closing
     * sequence, in code or not, and a heading or an id inside it has no anchor.
     *
     * @param list<PageLine> $lines
     */
    private static function endOfOnly(array $lines, int $begin): int
    {
        for ($index = $begin + 1; isset($lines[$index]); ++$index) {
            $line = $lines[$index];
            if ($line->matches(self::ONLY_END)) {
                return $index;
            }
            $problem = match (true) {
                str_contains($line->text, '-->') => 'a closing sequence beside text or in code inside',
                $line->matches(self::ANY_MARKER) => 'a marker inside',
                $line->heading !== null, !$line->inCode && LinkSyntax::idsIn($line->text) !== [] => 'a heading or an id, which the website does not have, inside',
                default => null,
            };
            if ($problem !== null) {
                throw MalformedPage::at($index + 1, \sprintf('%s the llms-only block opened at line %d', $problem, $begin + 1));
            }
        }

        throw MalformedPage::at($begin + 1, 'the block opened here is never closed');
    }

    /** @return list<PageLine> every line of the source */
    private static function annotated(string $source): array
    {
        $texts = explode("\n", str_replace(["\r\n", "\r"], "\n", $source));
        $inCode = self::codeLines($texts);
        $headings = [];
        $otherIds = [];
        foreach ($texts as $index => $text) {
            if ($inCode[$index]) {
                continue;
            }
            $ids = LinkSyntax::idsIn($text) ?? throw MalformedPage::at($index + 1, 'a link in a form the manual does not support');
            $heading = Heading::tryFromLine($text);
            if ($heading !== null) {
                $headings[$index] = $heading;
            }
            $otherIds = [...$otherIds, ...$ids];
        }
        $anchors = array_combine(array_keys($headings), HeadingAnchors::of(array_values($headings), $otherIds));

        $lines = [];
        foreach ($texts as $index => $text) {
            $lines[] = new PageLine($text, $inCode[$index], $headings[$index] ?? null, $anchors[$index] ?? null);
        }

        return $lines;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<bool>
     */
    private static function codeLines(array $texts): array
    {
        $fence = new Fence();
        $inCode = [];
        $openedAt = 0;
        foreach ($texts as $index => $text) {
            $wasOpen = $fence->isOpen();
            $inCode[] = $fence->covers($text);
            $openedAt = $wasOpen ? $openedAt : $index;
        }

        // Everything below such a fence would pass as code, markers included.
        return $fence->isOpen() ? throw MalformedPage::at($openedAt + 1, 'the code block opened here is never closed') : $inCode;
    }
}
