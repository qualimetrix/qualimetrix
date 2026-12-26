<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;
use Symfony\Component\Console\Exception\InvalidArgumentException;

/** What `qmx man` says instead of an article: what is wrong with the words and which commands to try. */
final class NoAnswer
{
    private const int CLOSE_ENTRIES = 10;

    /** @param list<string> $words */
    public static function toTooManyWords(array $words): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf(
            'Too many words: %s. The form is `%s`',
            implode(' ', $words),
            ManualCommandLine::ofWords('[<catalog>]', '<name>', '[<section>]'),
        ));
    }

    public static function toOption(string $option): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf('The manual describes no option `%s`. `qmx <command> --help` lists the options of a command.', $option));
    }

    public static function toSectionOfOption(string $option): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf('An option has no sections: %s', ManualCommandLine::ofWords($option)));
    }

    public static function toSection(Entry $entry, string $section): InvalidArgumentException
    {
        $commands = array_map(
            static fn(string $one): string => ManualCommandLine::to($entry->address, $one),
            array_column($entry->article->text->descendants(), 'name'),
        );

        return new InvalidArgumentException(\sprintf('`%s` has no section `%s`.', $entry->address->name, $section) . ($commands === []
            ? \sprintf(' It has no sections: %s', ManualCommandLine::to($entry->address))
            : " Its sections:\n" . self::listed($commands)));
    }

    public static function toName(ManualIndex $index, ?Catalog $catalog, string $name, ?string $section): InvalidArgumentException
    {
        $text = \sprintf('The manual has no %s `%s`.', $catalog === null ? 'entry' : $catalog->value, $name);
        $options = $catalog === null && CoveringEntry::ofOption($index, '--' . $name) !== [] ? [ManualCommandLine::ofWords('--' . $name)] : [];
        $close = self::close($index, $catalog, $name, $section);
        if ($close === [] && $options === []) {
            return new InvalidArgumentException($text . \sprintf(' Everything it has: %s', ManualCommandLine::ofWords($catalog?->value)));
        }

        $commands = array_map(static fn(Entry $entry): string => ManualCommandLine::to($entry->address, $entry->section), \array_slice($close, 0, self::CLOSE_ENTRIES));
        $more = \count($close) - \count($commands);

        return new InvalidArgumentException($text . " Close entries:\n" . self::listed([...$options, ...$commands])
            . ($more > 0 ? \sprintf("\n  and %d more; all: %s", $more, ManualCommandLine::ofWords($catalog?->value)) : ''));
    }

    /**
     * The second word is a section only if the first names an entry; here both may be words of one question.
     *
     * @return list<Entry>
     */
    private static function close(ManualIndex $index, ?Catalog $catalog, string $name, ?string $section): array
    {
        $headed = $section === null ? [] : $index->withHeading($catalog, $name . ' ' . $section);

        return $headed === [] ? $index->closeTo($catalog, $name) : $headed;
    }

    /** @param list<string> $commands */
    private static function listed(array $commands): string
    {
        return implode("\n", array_map(static fn(string $command): string => '  ' . $command, $commands));
    }
}
