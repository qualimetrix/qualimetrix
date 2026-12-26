<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;
use Symfony\Component\Console\Exception\InvalidArgumentException;

/**
 * Answers the words of `qmx man`.
 *
 * @qmx-threshold coupling.instability 0.81 -- The desk coordinates the lookup, the printing and the refusals for its one reader, the command; splitting it replaces one dependency by another, and the finite boundary keeps additional ones visible.
 */
final readonly class ManualDesk
{
    private const int CLOSE_ENTRIES = 10;

    private const array CATALOGS = [
        'rule' => 'rules, their groups and every finding code',
        'metric' => 'metric keys that no rule has, such as size.lloc',
        'config' => 'keys of qmx.yaml',
        'command' => 'commands',
        'format' => 'output formats',
        'guide' => 'tasks and concepts: installation, baseline, inline tags, CI',
    ];

    private const string FRONT_PAGE = <<<'TEXT'
        # Qualimetrix manual

        Everything the tool can do, offline. Ask for a name you see in a finding, an error or a configuration file.

            qmx man <name> [<section>]
            qmx man <catalog> [<name>] [<section>]

        Catalogs:

        %s
        Examples:

        - `qmx man guide capabilities`: what the tool can do, by task
        - `qmx man complexity.ccn`: what a rule measures, its limits and options
        - `qmx man failOn`: a key of qmx.yaml
        - `qmx man --fail-on`: a command line option
        - `qmx man rule`: all rules

        A long entry is cut and lists its remaining sections; `--full` prints it whole.

        TEXT;

    public function __construct(
        private ManualIndex $index,
        private ArticlePrinter $printer,
    ) {}

    /**
     * @param list<string> $words
     *
     * @throws InvalidArgumentException when nothing answers to the words
     */
    public function answer(array $words, Extent $extent): string
    {
        if ($words === []) {
            return $this->frontPage();
        }
        $catalog = Catalog::tryFrom($words[0]);
        $rest = $catalog === null ? $words : \array_slice($words, 1);
        if (\count($rest) > 2) {
            throw self::refusal(\sprintf(
                'too many words: %s. The form is `%s`',
                implode(' ', $words),
                ManualCommandLine::ofWords('[<catalog>]', '<name>', '[<section>]'),
            ));
        }
        if ($catalog !== null && $rest === []) {
            return $this->catalog($catalog);
        }

        return $this->entry($catalog, $rest[0], $rest[1] ?? null, $extent);
    }

    private function frontPage(): string
    {
        $catalogs = '';
        foreach (Catalog::cases() as $catalog) {
            $catalogs .= \sprintf(
                "- `%s` (%d): %s\n",
                ManualCommandLine::ofWords($catalog->value),
                \count($this->index->entries($catalog)),
                self::CATALOGS[$catalog->value],
            );
        }

        return \sprintf(self::FRONT_PAGE, $catalogs);
    }

    private function catalog(Catalog $catalog): string
    {
        $text = \sprintf("# %s: %s\n\nOpen one with `%s`.\n", ucfirst($catalog->value), self::CATALOGS[$catalog->value], ManualCommandLine::ofWords($catalog->value, '<name>'));
        $group = null;
        foreach ($this->index->entries($catalog) as $entry) {
            $current = $catalog === Catalog::Rule ? explode('.', $entry->address->name)[0] : '';
            $text .= ($current === $group ? '' : "\n") . \sprintf("- `%s`: %s\n", $entry->address->name, $entry->article->text->title);
            $group = $current;
        }
        foreach ($this->index->find(null, $catalog->value) as $entry) {
            $text .= \sprintf("\n`%s` is also an entry: `%s`\n", $entry->address->name, ManualCommandLine::to($entry->address));
        }

        return $text;
    }

    private function entry(?Catalog $catalog, string $name, ?string $section, Extent $extent): string
    {
        if ($catalog === null && str_starts_with($name, '--')) {
            return $this->option($name, $section, $extent);
        }
        $found = $this->index->find($catalog, $name);
        if (\count($found) > 1) {
            return self::candidates($name, $section, $found);
        }
        if ($found !== []) {
            return $this->open($found[0], $section, $extent);
        }

        $covering = CoveringEntry::find($this->index, $catalog, $name);
        if ($covering === null) {
            throw self::refusal($this->miss($catalog, $name));
        }

        return $covering->note . "\n\n" . $this->open($covering->entry, $section, $extent);
    }

    /** The section that describes the option, or the list of them. */
    private function option(string $option, ?string $section, Extent $extent): string
    {
        if ($section !== null) {
            throw self::refusal(\sprintf('an option has no sections: %s', ManualCommandLine::ofWords($option)));
        }
        $places = CoveringEntry::ofOption($this->index, $option);
        if ($places === []) {
            throw self::refusal(\sprintf('the manual describes no option `%s`. `qmx <command> --help` lists the options of a command.', $option));
        }
        if (\count($places) > 1) {
            return \sprintf("Several places describe `%s`:\n\n", $option) . implode('', array_map(
                static fn(CoveringEntry $place): string => \sprintf("- `%s`\n", ManualCommandLine::to($place->entry->address, $place->section)),
                $places,
            ));
        }

        return $places[0]->note . "\n\n" . $this->open($places[0]->entry, $places[0]->section, $extent);
    }

    private function open(Entry $entry, ?string $sectionName, Extent $extent): string
    {
        if ($sectionName === null) {
            return $this->printer->article($entry->address, $entry->article, $extent);
        }
        $part = $entry->article->part($sectionName);
        if ($part !== null) {
            return $this->printer->article($entry->address, $part, $extent, $part->text->name);
        }

        $commands = array_map(
            static fn(string $one): string => ManualCommandLine::to($entry->address, $one),
            array_column($entry->article->text->descendants(), 'name'),
        );

        throw self::refusal(\sprintf('`%s` has no section `%s`.', $entry->address->name, $sectionName) . ($commands === []
            ? \sprintf(' It has no sections: %s', ManualCommandLine::to($entry->address))
            : " Its sections:\n" . self::listed($commands)));
    }

    /** @param list<Entry> $found */
    private static function candidates(string $name, ?string $section, array $found): string
    {
        return \sprintf("`%s` names several entries:\n\n", $name) . implode('', array_map(
            static fn(Entry $entry): string => \sprintf(
                "- `%s`: %s\n",
                ManualCommandLine::ofWords($entry->address->catalog->value, $entry->address->name, $section),
                $entry->article->text->title,
            ),
            $found,
        ));
    }

    private function miss(?Catalog $catalog, string $name): string
    {
        $text = \sprintf('the manual has no %s `%s`.', $catalog === null ? 'entry' : $catalog->value, $name);
        $close = $this->index->closeTo($catalog, $name);
        $options = $catalog === null && CoveringEntry::ofOption($this->index, '--' . $name) !== [] ? [ManualCommandLine::ofWords('--' . $name)] : [];
        if ($close === [] && $options === []) {
            return $text . \sprintf(' Everything it has: %s', ManualCommandLine::ofWords($catalog?->value));
        }

        $commands = array_map(static fn(Entry $entry): string => ManualCommandLine::to($entry->address), \array_slice($close, 0, self::CLOSE_ENTRIES));
        $more = \count($close) - \count($commands);

        return $text . " Close entries:\n" . self::listed([...$options, ...$commands])
            . ($more > 0 ? \sprintf("\n  and %d more; all: %s", $more, ManualCommandLine::ofWords($catalog?->value)) : '');
    }

    /** @param list<string> $commands */
    private static function listed(array $commands): string
    {
        return implode("\n", array_map(static fn(string $command): string => '  ' . $command, $commands));
    }

    private static function refusal(string $summary): InvalidArgumentException
    {
        return new InvalidArgumentException(ucfirst($summary));
    }
}
