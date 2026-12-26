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
}
