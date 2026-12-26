<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

final readonly class PageLine
{
    /**
     * @param ?string $anchor the anchor of the heading on the website, null for any other line
     * @param int $number the number of the line on the page, from 1
     */
    public function __construct(
        public string $text,
        public bool $inCode = false,
        public ?Heading $heading = null,
        public ?string $anchor = null,
        public int $number = 0,
    ) {}

    /**
     * Where the text of the heading at an index ends: at the next heading of
     * the same or a higher level.
     *
     * @param list<self> $lines
     */
    public static function endOfHeading(array $lines, int $begin, int $end): int
    {
        $level = $lines[$begin]->heading->level ?? 0;
        for ($index = $begin + 1; $index < $end; ++$index) {
            if ($lines[$index]->heading !== null && $lines[$index]->heading->level <= $level) {
                return $index;
            }
        }

        return $end;
    }

    /** Fenced code matches no pattern: it is copied, not interpreted. */
    public function matches(string $pattern): bool
    {
        return !$this->inCode && preg_match($pattern, $this->text) === 1;
    }
}
