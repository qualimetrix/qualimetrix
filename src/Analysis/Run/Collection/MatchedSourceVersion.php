<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Core\Path\RelativePath;

/** Facts about the exact bytes that reached the parser. */
final readonly class MatchedSourceVersion
{
    public function __construct(
        public string $key,
        public bool $lineCompatible,
        public bool $generated,
    ) {}

    public static function fromBytes(?SourceVersionInterface $version, string $source): ?self
    {
        if ($version === null || !$version->matches($source)) {
            return null;
        }

        return new self(
            $version->key(),
            preg_match('/\r(?!\n)/', $source) === 0,
            GeneratedFileFilter::matchesHeader($source),
        );
    }

    /**
     * Both collection and final coverage can lose files before publication.
     *
     * @param list<RelativePath> $analyzed
     * @param array<string, self|string> $matches
     */
    public static function assertAnalyzed(array $analyzed, array $matches): void
    {
        foreach ($analyzed as $path) {
            unset($matches[$path->value()]);
            if ($matches === []) {
                return;
            }
        }
        if ($matches !== []) {
            throw new LogicException('Source version match outside successful collection');
        }
    }
}
