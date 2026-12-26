<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Manual\Page\HeadingAnchors;
use Qualimetrix\Manual\Page\PageLine;

/** A heading with the text below it, up to the next heading of the same or a higher level. */
final readonly class Section
{
    private const string SEE_ALSO = '**See also:**';

    /**
     * @param string $name unique within the article
     * @param list<PageLine> $introduction the heading and the text before the first subheading
     * @param list<Section> $subsections
     */
    private function __construct(
        public string $title,
        public string $name,
        public array $introduction,
        public array $subsections,
    ) {}

    /** @param non-empty-list<PageLine> $lines the text of an article without nested articles; begins with its heading */
    public static function ofArticle(array $lines): self
    {
        $headings = [];
        foreach ($lines as $index => $line) {
            if ($line->heading !== null) {
                $headings[$index] = $line->heading;
            }
        }
        $names = [];
        foreach (array_combine(array_keys($headings), HeadingAnchors::of(array_values($headings))) as $index => $anchor) {
            $name = self::withoutDashes($anchor);
            while (\in_array($name, $names, true)) {
                $name .= '_';
            }
            $names[$index] = $name;
        }

        return self::from($lines, $names, 0, \count($lines));
    }

    /** @return list<PageLine> */
    public function lines(): array
    {
        return array_merge($this->introduction, ...array_map(static fn(self $section): array => $section->lines(), $this->subsections));
    }

    /**
     * The closing links to related entries: everything from their label to the
     * end of the section, where the label has to stand.
     *
     * @return list<PageLine>
     */
    public function seeAlso(): array
    {
        $lines = $this->lines();
        $label = array_find_key($lines, static fn(PageLine $line): bool => $line->text === self::SEE_ALSO);

        return $label === null ? [] : \array_slice($lines, $label);
    }

    /** The heading has the option in a code span, with or without a value: `--config`, `--baseline=FILE`. */
    public function isAboutOption(string $option): bool
    {
        return self::names($option, $this->title);
    }

    /** A table row before the first subheading begins with a cell of options, this one among them. */
    public function hasRowAboutOption(string $option): bool
    {
        return array_any(
            $this->introduction,
            static fn(PageLine $line): bool => !$line->inCode
                && preg_match('/^\|\s*((?:`-[^`]+`(?:, )?)+)\s*\|/', $line->text, $cell) === 1
                && self::names($option, $cell[1]),
        );
    }

    private static function names(string $option, string $text): bool
    {
        return preg_match('/`' . preg_quote($option, '/') . '(?:=[^`]*)?`/', $text) === 1;
    }

    public function named(string $name): ?self
    {
        return array_find($this->descendants(), static fn(self $section): bool => $section->name === self::withoutDashes($name));
    }

    /** A heading may be an option such as `--config`; as a word of a command it would be taken for one. */
    private static function withoutDashes(string $name): string
    {
        return ltrim($name, '-');
    }

    /** @return list<Section> the subsections at any depth, in the order of the text */
    public function descendants(): array
    {
        $all = [];
        foreach ($this->subsections as $section) {
            $all = [...$all, $section, ...$section->descendants()];
        }

        return $all;
    }

    /**
     * @param list<PageLine> $lines
     * @param array<int, string> $names by the index of the heading line
     */
    private static function from(array $lines, array $names, int $begin, int $end): self
    {
        $index = $begin + 1;
        while ($index < $end && $lines[$index]->heading === null) {
            ++$index;
        }
        $introduction = \array_slice($lines, $begin, $index - $begin);

        $subsections = [];
        while ($index < $end) {
            $next = PageLine::endOfHeading($lines, $index, $end);
            $subsections[] = self::from($lines, $names, $index, $next);
            $index = $next;
        }

        return new self($lines[$begin]->heading->title ?? '', $names[$begin] ?? '', $introduction, $subsections);
    }
}
