<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Manual\Address\Article;
use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Address\Place;
use Qualimetrix\Manual\Contract\Catalog;

/**
 * An entry that certainly covers a name without one of its own, and the line
 * that says so. A merely similar entry is never one: it could pass for the answer.
 */
final readonly class CoveringEntry
{
    private function __construct(
        public Entry $entry,
        public string $note,
        public ?string $section = null,
    ) {}

    /** @param ?string $section the second word of the question */
    public static function find(ManualIndex $index, ?Catalog $catalog, string $name, ?string $section): ?self
    {
        return self::ofAggregate($index, $catalog, $name)
            ?? self::ofRule($index, $catalog, $name)
            ?? self::ofFamily($index, $catalog, $name)
            ?? self::ofViewKey($index, $catalog, $name)
            ?? self::ofNestedKey($index, $catalog, $name, $section)
            ?? self::ofEnclosingKey($index, $catalog, $name);
    }

    /**
     * The section under the heading of an option comes alone and names the other
     * places: a command may give the same name another meaning.
     *
     * @return list<self> several when only table rows describe the option
     */
    public static function ofOption(ManualIndex $index, string $option): array
    {
        $places = $index->optionPlaces($option);
        if ($places === [] || $places[0]->section?->isAboutOption($option) !== true) {
            return array_map(static fn(Place $place): self => self::atPlace($place, $option), $places);
        }

        $others = array_map(
            static fn(Place $place): string => self::command($place->article, $place->section?->name),
            \array_slice($places, 1),
        );

        return [self::atPlace($places[0], $option, $others === [] ? '' : "\nAlso described in: " . implode(', ', $others) . '.')];
    }

    private static function atPlace(Place $place, string $option, string $others = ''): self
    {
        return new self(
            new Entry($place->article->addresses[0], $place->article),
            \sprintf(
                '`%s` is described in %s; `qmx <command> --help` shows whether a command accepts it.%s',
                $option,
                self::command($place->article),
                $others,
            ),
            $place->section?->name,
        );
    }

    /** With several addresses the title comes first: the command of the first one need not accept the option. */
    private static function command(Article $article, ?string $section = null): string
    {
        $command = \sprintf('`%s`', ManualCommandLine::to($article->addresses[0], $section));

        return \count($article->addresses) > 1 ? \sprintf('"%s" (%s)', $article->text->title, $command) : $command;
    }

    /** `size.loc.avg` is the average of `size.loc`. */
    private static function ofAggregate(ManualIndex $index, ?Catalog $catalog, string $name): ?self
    {
        $base = MetricName::base($name);
        // Without the dot `size.max` would open the group `size`.
        if ($base === $name || !str_contains($base, '.') || !\in_array($catalog, [null, Catalog::Metric], true)) {
            return null;
        }
        $entry = $index->find(Catalog::Metric, $base)[0] ?? $index->find(Catalog::Rule, $base)[0] ?? null;

        return $entry === null ? null : new self($entry, \sprintf('`%s` has no entry of its own; the entry of `%s`:', $name, $base));
    }

    private static function ofRule(ManualIndex $index, ?Catalog $catalog, string $name): ?self
    {
        $rule = $catalog === Catalog::Metric ? $index->find(Catalog::Rule, $name)[0] ?? null : null;

        return $rule === null ? null : new self($rule, \sprintf('The catalog `metric` has no `%s`; this is the rule entry of that name:', $name));
    }

    private static function ofFamily(ManualIndex $index, ?Catalog $catalog, string $name): ?self
    {
        $family = $index->family($catalog, $name);

        return $family === null ? null : new self($family, \sprintf(
            'Projects define the names `%s.*` themselves; the manual cannot tell whether `%s` exists. How they work:',
            $family->address->name,
            $name,
        ));
    }

    /** These keys mean the same inside a view as directly below `architecture`. */
    private static function ofViewKey(ManualIndex $index, ?Catalog $catalog, string $name): ?self
    {
        if (!\in_array($catalog, [null, Catalog::Config], true) || preg_match('/^architecture\.views\.[^.]+\.((?:layers|allow|coverage|forbid_reach)\b.*)$/', $name, $path) !== 1) {
            return null;
        }
        $same = 'architecture.' . $path[1];
        $entry = $index->find(Catalog::Config, $same)[0] ?? $index->enclosing(Catalog::Config, $same);

        return $entry === null ? null : new self($entry, \sprintf(
            '`%s` is described under `%s`; it means the same inside a view:',
            $name,
            $entry->address->name,
        ));
    }

    /**
     * Several keys may end with one name; then none is certain. With a second
     * word that is no section, the two are rather words of one question.
     */
    private static function ofNestedKey(ManualIndex $index, ?Catalog $catalog, string $name, ?string $section): ?self
    {
        $keys = \in_array($catalog, [null, Catalog::Config], true) ? $index->keysEndingWith($name) : [];

        return \count($keys) !== 1 || ($section !== null && $keys[0]->article->part($section) === null)
            ? null
            : new self($keys[0], \sprintf('`%s` is described under `%s`:', $name, $keys[0]->address->name));
    }

    /** Without the catalog a rule group and a root key of the same name would compete. */
    private static function ofEnclosingKey(ManualIndex $index, ?Catalog $catalog, string $name): ?self
    {
        $key = \in_array($catalog, [null, Catalog::Config], true) ? $index->enclosing(Catalog::Config, $name) : null;
        if ($catalog === null && !str_contains($key->address->name ?? '', '.')) {
            return null;
        }

        return $key === null ? null : new self($key, \sprintf(
            '`%s` has no entry of its own, and the manual cannot tell whether the key exists. The nearest key above it is `%s`:',
            $name,
            $key->address->name,
        ));
    }
}
