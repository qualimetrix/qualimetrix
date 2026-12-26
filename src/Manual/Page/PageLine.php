<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

final readonly class PageLine
{
    /** @param ?string $anchor the anchor of the heading on the website, null for any other line */
    public function __construct(
        public string $text,
        public bool $inCode = false,
        public ?Heading $heading = null,
        public ?string $anchor = null,
    ) {}

    /** Fenced code matches no pattern: it is copied, not interpreted. */
    public function matches(string $pattern): bool
    {
        return !$this->inCode && preg_match($pattern, $this->text) === 1;
    }
}
