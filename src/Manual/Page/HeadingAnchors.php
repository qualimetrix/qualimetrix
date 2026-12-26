<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

/**
 * Names the headings of one text the way the website does, so an anchor in an
 * authored link names the same heading here and there.
 */
final class HeadingAnchors
{
    /**
     * @param list<Heading> $headings in the order of the text
     * @param list<string> $otherIds ids that links on the page carry
     *
     * @return list<string> one unique anchor per heading, in the same order
     */
    public static function of(array $headings, array $otherIds = []): array
    {
        $taken = array_fill_keys($otherIds, true);
        foreach ($headings as $heading) {
            if ($heading->explicitId !== null) {
                $taken[$heading->explicitId] = true;
            }
        }

        $anchors = [];
        foreach ($headings as $heading) {
            $anchor = $heading->explicitId;
            if ($anchor === null) {
                $anchor = self::slug($heading->title);
                while (isset($taken[$anchor])) {
                    $anchor = preg_match('/^(.+)_(\d+)$/', $anchor, $match) === 1
                        ? $match[1] . '_' . ((int) $match[2] + 1)
                        : $anchor . '_1';
                }
                $taken[$anchor] = true;
            }
            $anchors[] = $anchor;
        }

        return $anchors;
    }

    private static function slug(string $title): string
    {
        $text = (string) preg_replace(['/\[([^\]]*)\]\([^)]*\)/', '/[`*]/', '~</?[^>]*>~'], ['$1', '', ''], $title);
        $text = (string) preg_replace('/[^\w\- ]/u', '', mb_strtolower(trim($text)));

        return str_replace(' ', '-', $text);
    }
}
