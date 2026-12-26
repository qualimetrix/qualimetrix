<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;

/**
 * Answers the words of `qmx man`.
 *
 * @qmx-threshold coupling.instability 0.81 -- The desk coordinates the lookup, the printing and the refusals for its one reader, the command; splitting it replaces one dependency by another, and the finite boundary keeps additional ones visible.
 */
final readonly class ManualDesk
{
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
        - `qmx man rule architecture`: overview of a group, with its settings and guides

        A long entry is cut and lists its remaining sections; `--full` prints it whole.

        TEXT;

    public function __construct(
        private ManualIndex $index,
        private ArticlePrinter $printer,
    ) {}

    /** @param list<string> $words */
    public function answer(array $words, Extent $extent): string
    {
        if ($words === []) {
            return $this->frontPage();
        }
        $catalog = Catalog::tryFrom($words[0]);
        $rest = $catalog === null ? $words : \array_slice($words, 1);
        if (\count($rest) > 2) {
            throw NoAnswer::toTooManyWords($words);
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
        if ($catalog === Catalog::Rule) {
            $text .= \sprintf("A name without a dot opens the overview of its group: `%s`.\n", ManualCommandLine::ofWords('rule', 'architecture'));
        }
        $group = null;
        foreach (self::linesByArticle($this->index->entries($catalog)) as [$current, $line]) {
            $text .= ($current === $group ? '' : "\n") . $line;
            $group = $current;
        }
        foreach ($this->index->find(null, $catalog->value) as $entry) {
            $text .= \sprintf("\n`%s` is also an entry: `%s`\n", $entry->address->name, ManualCommandLine::to($entry->address));
        }

        return $text;
    }

    /**
     * Names that open one article share a line.
     *
     * @param list<Entry> $entries
     *
     * @return list<array{string, string}> the group and the line
     */
    private static function linesByArticle(array $entries): array
    {
        $same = [];
        foreach ($entries as $entry) {
            $same[self::group($entry) . ' ' . spl_object_id($entry->article)][] = $entry;
        }

        return array_map(static fn(array $entries): array => [
            self::group($entries[0]),
            \sprintf(
                "- %s: %s\n",
                implode(', ', array_map(static fn(Entry $entry): string => \sprintf('`%s`', $entry->address->name), $entries)),
                $entries[0]->article->text->title,
            ),
        ], array_values($same));
    }

    private static function group(Entry $entry): string
    {
        return $entry->address->catalog === Catalog::Rule ? explode('.', $entry->address->name)[0] : '';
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
            return self::otherKeys($catalog, $name, $found[0], $this->index->keysEndingWith($name)) . $this->open($found[0], $section, $extent);
        }

        $covering = CoveringEntry::find($this->index, $catalog, $name, $section);
        if ($covering === null) {
            throw NoAnswer::toName($this->index, $catalog, $name, $section);
        }

        return $covering->note . "\n\n" . $this->open($covering->entry, $section, $extent);
    }

    /** @param list<Entry> $keys */
    private static function otherKeys(?Catalog $catalog, string $name, Entry $opened, array $keys): string
    {
        $others = array_filter($keys, static fn(Entry $key): bool => $key->article !== $opened->article);

        return $catalog !== null || $others === [] ? '' : \sprintf(
            "Another key ends with `%s`: %s.\n\n",
            $name,
            implode(', ', array_map(static fn(Entry $key): string => \sprintf('`%s`', ManualCommandLine::to($key->address)), $others)),
        );
    }

    /** The section that describes the option, or the list of them. */
    private function option(string $option, ?string $section, Extent $extent): string
    {
        if ($section !== null) {
            throw NoAnswer::toSectionOfOption($option);
        }
        $places = CoveringEntry::ofOption($this->index, $option);
        if ($places === []) {
            throw NoAnswer::toOption($option);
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

        throw NoAnswer::toSection($entry, $sectionName);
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
}
