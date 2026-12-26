<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Rendering;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Page\Fence;
use Qualimetrix\Manual\Page\LinkSyntax;
use Qualimetrix\Manual\Page\MalformedPage;
use Qualimetrix\Manual\Page\PageLine;

/**
 * Turns the syntax of the manual into compact plain markdown: callouts become
 * quotes, tabs become titled parts, table padding, rulers and comments go.
 * Fenced code is copied as written.
 */
final readonly class CompactRenderer
{
    private const string CALLOUT = '/^(?:!!!|\?\?\?\+?)\s+(\w+)\s*(?:"([^"]*)")?\s*$/';
    private const string ANCHOR_LINE = '~^\s*<a id="[^"]*"></a>\s*$~';
    private const string HEADING_ID = '/^(#{1,6} .*?)\s*\{\s*#[^}]*\}\s*$/';
    private const string TAB = '/^===\s+"([^"]+)"\s*$/';

    public function __construct(private LinkTarget $links) {}

    /**
     * @param RelativePath $page the page the lines come from; relative links start there
     * @param list<PageLine> $lines
     *
     * @throws MalformedPage when a link does not stay inside the documentation
     */
    public function render(RelativePath $page, array $lines): string
    {
        $fence = new Fence();
        $result = [];
        foreach ($this->renderLines($page, array_map(static fn(PageLine $line): string => $line->text, $lines)) as $line) {
            if ($fence->covers($line) || $line !== '' || end($result) !== '') {
                $result[] = $line;
            }
        }

        return trim(implode("\n", $result)) . "\n";
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function renderLines(RelativePath $page, array $lines): array
    {
        $result = [];
        $fence = new Fence();
        $count = \count($lines);

        for ($index = 0; $index < $count; ++$index) {
            $line = $lines[$index];

            if ($fence->covers($line)) {
                $result[] = $line;
            } elseif ($this->isMarkupOnly($line)) {
                continue;
            } elseif (preg_match(self::CALLOUT, $line, $callout) === 1) {
                $body = $this->renderLines($page, self::indentedBody($lines, $index));
                $title = ($callout[2] ?? '') !== '' ? $callout[2] : ucfirst(strtolower($callout[1]));
                $result[] = \sprintf('> **%s:**', $title);
                foreach ($body as $row) {
                    $result[] = rtrim('> ' . $row);
                }
                $result[] = '';
            } elseif (preg_match(self::TAB, $line, $tab) === 1) {
                $body = $this->renderLines($page, self::indentedBody($lines, $index));
                $result = [...$result, \sprintf('**%s:**', $tab[1]), '', ...$body, ''];
            } else {
                $result[] = $this->renderLinks($page, self::withoutTablePadding($this->withoutHeadingId($line)));
            }
        }

        return $result;
    }

    private function isMarkupOnly(string $line): bool
    {
        return preg_match('/^---\s*$|^\s*<!--.*-->\s*$/', $line) === 1
            || (!$this->links->usesAnchors() && preg_match(self::ANCHOR_LINE, $line) === 1);
    }

    private function withoutHeadingId(string $line): string
    {
        return $this->links->usesAnchors() ? $line : (string) preg_replace(self::HEADING_ID, '$1', $line);
    }

    /**
     * The indented block below a line, without its indentation and trailing
     * blank lines. Moves the index to the last line of the block.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function indentedBody(array $lines, int &$index): array
    {
        $body = [];
        while (isset($lines[$index + 1]) && (str_starts_with($lines[$index + 1], '    ') || trim($lines[$index + 1]) === '')) {
            $body[] = substr($lines[++$index], 4);
        }
        while ($body !== [] && trim($body[array_key_last($body)]) === '') {
            array_pop($body);
        }

        return $body;
    }

    private static function withoutTablePadding(string $line): string
    {
        if (!str_starts_with(ltrim($line), '|')) {
            return $line;
        }
        if (preg_match('/^[\s|:-]+$/', $line) === 1) {
            $line = (string) preg_replace('/-{4,}/', '---', $line);
        }

        return (string) preg_replace('/ {2,}/', ' ', $line);
    }

    private function renderLinks(RelativePath $page, string $line): string
    {
        return (string) preg_replace_callback(
            LinkSyntax::PATTERN,
            function (array $match) use ($page): string {
                $link = PageLink::tryFrom($match['address'], $page);
                $address = $link === null ? $match['address'] : $this->links->addressOf($link);

                return \sprintf('](%s%s)', $address, $match['title'] ?? '');
            },
            $line,
        );
    }
}
