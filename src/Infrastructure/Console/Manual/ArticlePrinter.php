<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Manual\Address\Article;
use Qualimetrix\Manual\Address\Section;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Rendering\CompactRenderer;

/**
 * Prints an article or a section. A long one is cut at a subheading, and what
 * was left out is listed with its size and command.
 */
final readonly class ArticlePrinter
{
    private const int EXCERPT_LENGTH = 8000;

    public function __construct(private CompactRenderer $renderer) {}

    /** @param ?string $section the name under which the article is a part of the one at the address */
    public function article(ManualAddress $address, Article $article, Extent $extent, ?string $section = null): string
    {
        return $extent === Extent::Whole
            ? $this->renderer->render($article->page, $article->wholeText)
            : $this->excerpt($address, $article, $section) . $this->nested($article);
    }

    private function excerpt(ManualAddress $address, Article $article, ?string $section): string
    {
        $text = $article->text;
        $whole = $this->renderer->render($article->page, $text->lines());
        if ($text->subsections === [] || self::length($whole) <= self::EXCERPT_LENGTH) {
            return $whole;
        }

        $printed = $this->renderer->render($article->page, $text->introduction);
        $left = $text->subsections;
        do {
            $printed .= "\n" . $this->renderer->render($article->page, array_shift($left)->lines());
        } while ($left !== [] && self::length($printed . $this->renderer->render($article->page, $left[0]->lines())) <= self::EXCERPT_LENGTH);
        if ($left === []) {
            return $printed;
        }

        $command = ManualCommandLine::to($address, $section);

        $related = $left[array_key_last($left)]->seeAlso();
        if ($related !== []) {
            $printed .= "\n" . $this->renderer->render($article->page, $related);
        }

        return $printed . "\n" . \sprintf("This is an excerpt; `%s --full` prints everything. Left out:\n\n", $command)
            . implode('', array_map(
                fn(Section $section): string => $this->entry($section->title, $this->renderer->render($article->page, $section->lines()), ManualCommandLine::to($address, $section->name)),
                $left,
            ));
    }

    private function nested(Article $article): string
    {
        if ($article->nested === []) {
            return '';
        }

        return "\nEntries of their own on this subject:\n\n" . implode('', array_map(
            fn(Article $nested): string => $this->entry(
                $nested->text->title,
                $this->renderer->render($nested->page, $nested->wholeText),
                ManualCommandLine::to($nested->addresses[0]),
            ),
            $article->nested,
        ));
    }

    private function entry(string $title, string $text, string $command): string
    {
        return \sprintf("- %s (%s characters): `%s`\n", $title, number_format(self::length($text)), $command);
    }

    private static function length(string $text): int
    {
        return mb_strlen($text);
    }
}
