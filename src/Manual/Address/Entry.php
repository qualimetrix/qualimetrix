<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Manual\Contract\ManualAddress;

/** An address and the article it opens. */
final readonly class Entry
{
    public function __construct(
        public ManualAddress $address,
        public Article $article,
    ) {}
}
