<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Manual\Contract\ManualAddress;

/** An address and the article it opens, or a section of it when only that section fits a question. */
final readonly class Entry
{
    public function __construct(
        public ManualAddress $address,
        public Article $article,
        public ?string $section = null,
    ) {}
}
