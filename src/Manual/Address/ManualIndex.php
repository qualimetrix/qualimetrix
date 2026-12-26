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
     * Exact matches only; spellings of one name are equal.
     *
     * @return list<Entry> in the order of the catalogs
     */
    public function find(?Catalog $catalog, string $name): array
    {
        return array_values(array_filter(
            $this->entries($catalog),
            static fn(Entry $entry): bool => $entry->address->names($name),
        ));
    }

    /**
     * The entry that covers all names with one beginning, declared as
     * `beginning.*`. It is an answer, not a name to ask for, so it is in no list.
     */
    public function family(?Catalog $catalog, string $name): ?Entry
    {
        $this->entries();
        $wanted = ManualAddress::normalized($name);

        return array_find(
            $this->families,
            static fn(Entry $entry): bool => ($catalog ?? $entry->address->catalog) === $entry->address->catalog
                && str_starts_with($wanted, substr($entry->address->name, 0, -1)),
        );
    }

    /**
     * The entry for the longest beginning of a dotted name that has one.
     */
    public function enclosing(Catalog $catalog, string $name): ?Entry
    {
        $segments = explode('.', $name);
        while (array_pop($segments) !== null && $segments !== []) {
            $found = $this->find($catalog, implode('.', $segments));
            if ($found !== []) {
                return $found[0];
            }
        }

        return null;
    }

    /** @return list<Entry> the closest first; empty when nothing resembles the name */
    public function closeTo(?Catalog $catalog, string $name): array
    {
        return CloseEntries::to($name, $this->entries($catalog));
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
        foreach (array_merge(...array_map(static fn(Article $article): array => $article->flattened(), $articles)) as $article) {
            foreach ($article->addresses as $address) {
                if (str_ends_with($address->name, '.*')) {
                    $this->families[] = new Entry($address, $article);

                    continue;
                }
                $key = array_search($address->catalog, Catalog::cases(), true) . ' ' . ManualAddress::normalized($address->name);
                if (isset($entries[$key])) {
                    throw ManualUnavailable::in($this->library->directory, \sprintf('"%s %s" is declared twice', $address->catalog->value, $address->name));
                }
                $entries[$key] = new Entry($address, $article);
            }
        }
        ksort($entries, \SORT_STRING);

        return array_values($entries);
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
