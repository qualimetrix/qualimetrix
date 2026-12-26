<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

final readonly class Heading
{
    private const string EXPLICIT_ID = '/\s*\{\s*#([\w.-]+)\s*\}\s*$/';

    private function __construct(
        public int $level,
        public string $title,
        public ?string $explicitId,
    ) {}

    /** The line must be outside fenced code. */
    public static function tryFromLine(string $line): ?self
    {
        if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $match) !== 1) {
            return null;
        }

        $id = preg_match(self::EXPLICIT_ID, $match[2], $explicit) === 1 ? $explicit[1] : null;

        return new self(\strlen($match[1]), trim((string) preg_replace(self::EXPLICIT_ID, '', $match[2])), $id);
    }
}
