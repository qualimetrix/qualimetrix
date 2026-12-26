<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Address;

use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Manual\Contract\Catalog;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\ManualUnavailable;
use Qualimetrix\Manual\Page\MalformedPage;

/** Every entry of the manual by its address. The texts are read on the first question. */
final class ManualIndex
{
    private const string MAP_PAGE = 'llms.txt';

    /** @var ?list<Entry> */
    private ?array $entries = null;

    /** @var list<Entry> */
    private array $families = [];

    /** @var array<string, PagePlaces> */
    private array $places = [];

    public function __construct(private readonly ManualLibrary $library) {}

    /**
     * Exact matches only; spellings of one name are equal. A key may carry the
     * numbers of list elements, as an error writes it.
     *
     * @return list<Entry> in the order of the catalogs
     */
    public function find(?Catalog $catalog, string $name): array
    {
        $name = self::withoutElements($name);

        return array_values(array_filter(
            $this->entries($catalog),
            static fn(Entry $entry): bool => $entry->address->names($name),
        ));
    }

    /** @return list<Entry> the keys that end with the name, such as `architecture.layers.exposes` for `exposes` */
    public function keysEndingWith(string $name): array
    {
        $name = self::withoutElements($name);

        return array_values(array_filter(
            $this->entries(Catalog::Config),
            static fn(Entry $entry): bool => $entry->address->endsWith($name),
        ));
    }

    /** The entry `X` whose article also has the address `X.*`, for any name below `X`. */
    public function family(?Catalog $catalog, string $name): ?Entry
    {
        return array_find(
            $this->families(),
            static fn(Entry $entry): bool => ($catalog ?? $entry->address->catalog) === $entry->address->catalog
                && str_starts_with(ManualAddress::normalized($name), ManualAddress::normalized($entry->address->name) . '.'),
        );
    }

    /** @return list<Entry> */
    public function families(): array
    {
        $this->entries();

        return $this->families;
    }

    /**
     * The entry for the longest beginning of a key that has one. An error names
     * an element of a list by its number, as in `architecture.layers[0].name`.
     */
    public function enclosing(Catalog $catalog, string $name): ?Entry
    {
        $wanted = ManualAddress::normalized(self::withoutElements($name));
        $longest = null;
        foreach ($this->entries($catalog) as $entry) {
            $beginning = ManualAddress::normalized($entry->address->name);
            if (str_starts_with($wanted, $beginning)
                && \in_array($wanted[\strlen($beginning)] ?? '', ['', '.', '['], true)
                && \strlen($beginning) > \strlen($longest?->address->name ?? '')
            ) {
                $longest = $entry;
            }
        }

        return $longest;
    }

    /** @return list<Entry> the closest first; empty when nothing resembles the name */
    public function closeTo(?Catalog $catalog, string $name): array
    {
        return CloseEntries::to(self::withoutElements($name), $this->entries($catalog));
    }

    /** @return list<Entry> those with a heading where every one of the words begins a word */
    public function withHeading(?Catalog $catalog, string $words): array
    {
        return CloseEntries::withHeading($words, $this->entries($catalog));
    }

    /** @return list<Entry> sorted by catalog and name */
    public function entries(?Catalog $catalog = null): array
    {
        $this->entries ??= $this->read();

        return $catalog === null ? $this->entries : array_values(array_filter(
            $this->entries,
            static fn(Entry $entry): bool => $entry->address->catalog === $catalog,
        ));
    }

    /**
     * Where a link leads, or null for a page that is not part of the manual.
     *
     * @param ?string $anchor of the website; any element of the page may carry it
     */
    public function placeOf(RelativePath $page, ?string $anchor): ?Place
    {
        $this->entries();

        return ($this->places[$page->value()] ?? null)?->at($anchor);
    }

    /**
     * Where a command line option is described: the section whose heading names
     * it, if there is one, then every section with a table row about it.
     *
     * @return list<Place>
     */
    public function optionPlaces(string $option): array
    {
        $articles = [];
        foreach ($this->entries() as $entry) {
            $articles[spl_object_id($entry->article)] = $entry->article;
        }

        $headed = [];
        $rows = [];
        foreach ($articles as $article) {
            foreach ([$article->text, ...$article->text->descendants()] as $section) {
                $place = new Place($article, $section === $article->text ? null : $section);
                if ($section->isAboutOption($option)) {
                    $headed[] = $place;
                } elseif ($section->hasRowAboutOption($option)) {
                    $rows[] = $place;
                }
            }
        }

        return [...\array_slice($headed, 0, 1), ...$rows];
    }

    /** @return list<Entry> */
    private function read(): array
    {
        $articles = [];
        foreach ($this->library->pages() as $path) {
            $articles[] = $this->article($path, $this->library->source($path), []);
        }
        $articles[] = $this->article(
            RelativePath::fromString(self::MAP_PAGE),
            $this->library->index(),
            [new ManualAddress(Catalog::Guide, 'capabilities')],
        );

        $entries = [];
        $families = [];
        foreach (array_merge(...array_map(static fn(Article $article): array => $article->flattened(), $articles)) as $article) {
            foreach ($article->addresses as $address) {
                if (str_ends_with($address->name, '.*')) {
                    $families[] = new Entry(new ManualAddress($address->catalog, substr($address->name, 0, -2)), $article);

                    continue;
                }
                $key = self::key($address);
                if (isset($entries[$key])) {
                    throw ManualUnavailable::in($this->library->directory, \sprintf('"%s %s" is declared twice', $address->catalog->value, $address->name));
                }
                $entries[$key] = new Entry($address, $article);
            }
        }
        ksort($entries, \SORT_STRING);
        $this->families = $this->besideTheirOwnNames($families, $entries);

        return array_values($entries);
    }

    /**
     * The own name of a family is what the answer prints, so its article has to have it.
     *
     * @param list<Entry> $families
     * @param array<string, Entry> $entries by key
     *
     * @return list<Entry>
     */
    private function besideTheirOwnNames(array $families, array $entries): array
    {
        foreach ($families as $family) {
            if (($entries[self::key($family->address)] ?? null)?->article !== $family->article) {
                throw ManualUnavailable::in($this->library->directory, \sprintf('"%s %s.*" is not beside the address without the asterisk', $family->address->catalog->value, $family->address->name));
            }
        }

        return $families;
    }

    /** `architecture.layers[0].name` is the key `architecture.layers.name` of one element. */
    private static function withoutElements(string $name): string
    {
        return (string) preg_replace('/(?<=[\w\]])\[[^\]]*\]/', '', $name);
    }

    /** Orders by catalog, then by name. */
    private static function key(ManualAddress $address): string
    {
        return array_search($address->catalog, Catalog::cases(), true) . ' ' . ManualAddress::normalized($address->name);
    }

    /** @param list<ManualAddress> $assigned */
    private function article(RelativePath $path, string $source, array $assigned): Article
    {
        try {
            $places = PagePlaces::onPage($path, $source, $assigned);
        } catch (MalformedPage $malformed) {
            throw ManualUnavailable::in($this->library->directory, \sprintf('%s: %s', $path->value(), $malformed->getMessage()), $malformed);
        }
        $this->places[$path->value()] = $places;

        return $places->article;
    }
}
