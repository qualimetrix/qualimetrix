<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Matching;

use Closure;
use Qualimetrix\Analysis\Evidence\Duplication\Nesting\NestedCopies;
use Qualimetrix\Analysis\Evidence\Duplication\Nesting\PartialPlaces;
use Qualimetrix\Core\Path\RelativePath;

/**
 * Turns the retained matches of one search into blocks: each copy gets its
 * lines and hint, and learns whether a longer block already holds it.
 */
final readonly class DuplicateBlockBuilder
{
    private NestedCopies $nested;
    private ContentHintExtractor $hintExtractor;

    /**
     * @param list<array{int, list<int>}> $matches Token length and packed copy positions
     * @param Closure(int, int): array{int, int, int} $span File index and half-open token interval
     */
    public function __construct(
        private DuplicateSearchRequest $request,
        private array $matches,
        private Closure $span,
    ) {
        $this->nested = new NestedCopies($matches);
        $this->hintExtractor = new ContentHintExtractor();
    }

    /** @return list<DuplicateBlock> */
    public function build(): array
    {
        $locations = [];
        foreach ($this->matches as $match => [, $copies]) {
            $locations[] = array_map(fn(int $copy): DuplicateLocation => $this->location($match, $copy), array_keys($copies));
        }

        $places = new PartialPlaces($this->matches, $locations);
        $blocks = [];
        foreach ($this->matches as $match => [$length, $copies]) {
            [$fileIndex, $start] = ($this->span)($copies[0], $length);
            $blocks[] = new DuplicateBlock(
                locations: $this->withPartialCopies($match, $locations[$match], $places),
                tokens: $length,
                contentHash: DuplicateContentMerger::contentHash($this->request->retokenized->streams[$fileIndex], $start, $length),
            );
        }

        return $blocks;
    }

    private function location(int $match, int $copy): DuplicateLocation
    {
        [$length, $copies] = $this->matches[$match];
        [$fileIndex, $start, $end] = ($this->span)($copies[$copy], $length);
        $tokens = $this->request->retokenized->streams[$fileIndex];
        $source = $this->request->retokenized->sources[$fileIndex] ?? null;

        return new DuplicateLocation(
            file: RelativePath::fromString($this->request->filePaths[$fileIndex]),
            startLine: $tokens->startLine($start),
            endLine: $tokens->endLine($end - 1),
            codeLines: $tokens->coveredLines($start, $length),
            hint: $source !== null ? $this->hintExtractor->extract($source, $tokens->startByte($start), $tokens->endByte($end - 1)) : null,
            covered: $this->nested->isCovered($match, $copy),
        );
    }

    /**
     * @param list<DuplicateLocation> $locations
     *
     * @return list<DuplicateLocation>
     */
    private function withPartialCopies(int $match, array $locations, PartialPlaces $places): array
    {
        $own = [];
        foreach ($locations as $copy => $location) {
            [$first, $count] = $places->of($match, $this->nested->nestedIn($match, $copy));
            $own[] = $count === 0 ? $location : $location->withPartialCopies($first, $count);
        }

        return $own;
    }
}
