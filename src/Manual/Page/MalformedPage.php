<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

use RuntimeException;

final class MalformedPage extends RuntimeException
{
    public static function at(int $line, string $problem): self
    {
        return new self(\sprintf('line %d: %s', $line, $problem));
    }

    public static function link(string $address): self
    {
        return new self(\sprintf('link to %s, which is no page inside the documentation', $address));
    }
}
