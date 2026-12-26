<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

/** The one form of a link the manual supports: `[text](address "title"){ #id }`. */
final class LinkSyntax
{
    /** Everything after the text. Groups: address, title with its leading space, id. */
    public const string PATTERN = '/\]\((?<address>[^)\s]+)(?<title>\s+"[^"]*")?\)(?:\{\s*#(?<id>[\w.-]+)\s*\})?/';

    /**
     * The ids that the links of a line carry, or null when the line has a link
     * in another form: nothing would follow it or count its id.
     *
     * @return ?list<string>
     */
    public static function idsIn(string $line): ?array
    {
        $prose = self::withoutCode($line);
        if (preg_match('/\]\(|^\s*\[[^\]]+\]:\s/', (string) preg_replace(self::PATTERN, '', $prose)) === 1) {
            return null;
        }
        preg_match_all(self::PATTERN, $prose, $matches);

        return array_values(array_filter($matches['id'], static fn(string $id): bool => $id !== ''));
    }

    public static function withoutCode(string $line): string
    {
        return (string) preg_replace('/(`+).*?\1/', '', $line);
    }
}
