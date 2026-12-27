<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceBinding;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceProof;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Source\GeneratedHeader;
use Qualimetrix\Analysis\Run\Source\SourceStat;
use Qualimetrix\Analysis\Run\Source\SourceStream;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** Reads one eligible source candidate into one immutable run snapshot. */
final class SourceReader
{
    /** @param (Closure(resource): (string|false))|null $readStream */
    public function __construct(private readonly ?Closure $readStream = null) {}

    /** Relative inputs in the parent and fallback must use the worker's project root. */
    public static function projectFile(SplFileInfo $file, AbsolutePath $root): SplFileInfo
    {
        $name = $file->getPathname();
        $absolute = PathFactory::fromCliArgument($name, $root)->value();

        return $name === $absolute ? $file : new SplFileInfo($absolute);
    }

    public static function publishedPath(SplFileInfo $file, AbsolutePath $root): RelativePath
    {
        return PathFactory::published(PathFactory::fromCliArgument($file->getPathname(), $root), $root);
    }

    public static function capture(string $correlation, int $ordinal, SplFileInfo $file, AbsolutePath $root): SourceSlot
    {
        $path = PathFactory::fromCliArgument($file->getPathname(), $root);
        $sample = SourceStat::capture($path->value());

        return new SourceSlot(
            $correlation,
            $ordinal,
            $path,
            PathFactory::published($path, $root),
            $sample === null ? null : new SourceBinding(...$sample),
        );
    }

    public function read(SplFileInfo $file, ?SourceSlot $slot = null, ?SourceProof &$proof = null): string|UnreadableSource
    {
        $proof = null;
        if ($slot !== null) {
            clearstatcache(true);
        }

        if (!$file->isFile()) {
            return new UnreadableSource('File does not exist or is not a regular file');
        }
        if (!$file->isReadable()) {
            return new UnreadableSource('File is not readable');
        }

        $path = $file->getPathname();
        $source = $slot === null ? @file_get_contents($path) : $this->observed($path, $slot, $proof);

        return $source === false ? new UnreadableSource('Failed to read file contents') : $source;
    }

    /** Classify the parser input alike for version matches and observation proofs. */
    public static function isGenerated(string $source): bool
    {
        return GeneratedHeader::matches($source);
    }

    private function observed(string $path, SourceSlot $slot, ?SourceProof &$proof): string|false
    {
        $source = SourceStream::read($path, $slot->lexicalPath, $this->readStream, $stable);
        $binding = $slot->binding;
        if ($source !== false && $stable !== null && $binding?->sameAs(new SourceBinding(...$stable)) === true) {
            $proof = new SourceProof(hash('sha256', $source), \strlen($source), self::isGenerated($source), $binding);
        }

        return $source;
    }
}
