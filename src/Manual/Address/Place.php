<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

/** Where a link inside the manual leads: an article, or a section of it. */
final readonly class Place
{
    public function __construct(
        public Article $article,
        public ?Section $section = null,
    ) {}
}
