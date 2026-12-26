<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

/**
 * The lines of a page that agents read: `llms:skip` blocks are left out and
 * `llms-only` blocks are unfolded.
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
    private const string ANY_MARKER = '/<!--\s*llms(?::skip|-only)/';

    /** @param list<PageLine> $lines */
    private function __construct(public array $lines) {}

    /** @throws MalformedPage when the markers do not pair up */
    public static function fromSource(string $source): self
    {
        $lines = self::annotated($source);
        $kept = [];
        for ($index = 0; isset($lines[$index]); ++$index) {
            $text = $lines[$index]->text;
            if (preg_match(self::SKIP_BEGIN, $text) === 1) {
                $index = self::endOfSkip($lines, $index);
                $kept[] = new PageLine('');
            } elseif (preg_match(self::ONLY_BEGIN, $text) === 1) {
                $end = self::endOfOnly($lines, $index);
                $kept = [...$kept, ...\array_slice($lines, $index + 1, $end - $index - 1)];
                $index = $end;
            } elseif (preg_match(self::ANY_MARKER, $text) === 1) {
                throw MalformedPage::at($index + 1, 'a marker that opens no block, or shares its line with text');
            } else {
                $kept[] = $lines[$index];
            }
        }

        return new self($kept);
    }

    /** @param list<PageLine> $lines */
    private static function endOfSkip(array $lines, int $begin): int
    {
        for ($index = $begin + 1; isset($lines[$index]); ++$index) {
            if (preg_match(self::SKIP_END, $lines[$index]->text) === 1) {
                return $index;
            }
            if (preg_match(self::ANY_MARKER, $lines[$index]->text) === 1) {
                throw MalformedPage::at($index + 1, \sprintf('a marker inside the llms:skip block opened at line %d', $begin + 1));
            }
        }

        throw MalformedPage::at($begin + 1, 'the block opened here is never closed');
    }

    /** @param list<PageLine> $lines */
    private static function endOfOnly(array $lines, int $begin): int
    {
        for ($index = $begin + 1; isset($lines[$index]); ++$index) {
            if (preg_match(self::ONLY_END, $lines[$index]->text) === 1) {
                return $index;
            }
            if (str_contains($lines[$index]->text, '-->')) {
                throw MalformedPage::at($index + 1, \sprintf('the llms-only block opened at line %d must close on a line of its own', $begin + 1));
            }
        }

        throw MalformedPage::at($begin + 1, 'the block opened here is never closed');
    }

    /** @return list<PageLine> every line of the source */
    private static function annotated(string $source): array
    {
        $texts = explode("\n", str_replace(["\r\n", "\r"], "\n", $source));
        $fence = new Fence();
        $headings = [];
        foreach ($texts as $index => $text) {
            $heading = $fence->covers($text) ? null : Heading::tryFromLine($text);
            if ($heading !== null) {
                $headings[$index] = $heading;
            }
        }
        $anchors = array_combine(array_keys($headings), HeadingAnchors::of(array_values($headings)));

        $lines = [];
        foreach ($texts as $index => $text) {
            $lines[] = new PageLine($text, $headings[$index] ?? null, $anchors[$index] ?? null);
        }

        return $lines;
    }
}
