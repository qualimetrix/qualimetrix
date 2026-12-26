<?php

declare(strict_types=1);

namespace Qualimetrix\ManualPublication;

/**
 * Compares the anchors the manual computes with those of the built website.
 * The manual reads a small part of markdown, so whatever the site reads
 * differently shows up here instead of sending a link to another section.
 */
final readonly class SiteAnchors
{
    public function __construct(private string $siteDirectory) {}

    /**
     * @param array<string, list<string>> $anchors of all headings, by page path
     *
     * @return list<string>
     */
    public function problems(array $anchors): array
    {
        $problems = [];
        foreach ($anchors as $page => $computed) {
            $path = preg_replace('~(^|/)index\.md$|\.md$~', '/', $page) . 'index.html';
            $html = @file_get_contents($this->siteDirectory . '/' . ltrim($path, '/'));
            if ($html === false) {
                $problems[] = \sprintf('%s: the site has no page to compare the headings with', $page);

                continue;
            }
            preg_match_all('/<h[1-6]\b[^>]*\sid="([^"]+)"/', $html, $matches);
            if ($matches[1] !== $computed) {
                $different = [...array_diff($matches[1], $computed), ...array_diff($computed, $matches[1])];
                $problems[] = \sprintf(
                    '%s: headings are not read as on the site, starting at %s',
                    $page,
                    $different === [] ? 'their order' : '#' . $different[0],
                );
            }
        }

        return $problems;
    }
}
