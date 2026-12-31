<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source;

use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

/**
 * Evidence from the actual classification read, including files that never reach collection.
 *
 * @phpstan-import-type Sample from SourceStat
 */
final class RequiredHeaders implements GeneratedFileFilterInterface
{
    /** @var array<string, string> */
    private array $digests = [];

    /** @param array<string, Sample> $files */
    public function __construct(
        private readonly array $files,
        private readonly AbsolutePath $root,
        private readonly GeneratedFileFilterInterface $ordinary,
    ) {}

    public function isGenerated(SplFileInfo $file): ?bool
    {
        $input = $file->getPathname();
        $relative = AbsolutePath::fromString($input)->tryRelativizeTo($this->root)?->value();
        if ($relative === null || !isset($this->files[$relative])) {
            return $this->ordinary->isGenerated($file);
        }
        $header = self::read($input, $this->files[$relative]);
        if ($header === null) {
            return null;
        }
        $this->digests[$relative] = hash('sha256', $header);

        return GeneratedHeader::matches($header);
    }

    public function verifiedClassification(string $relative): ?bool
    {
        if (!isset($this->digests[$relative])) {
            return null;
        }
        $expected = $this->files[$relative];
        $header = self::read($expected['canonicalPath'], $expected);

        return $header !== null && hash('sha256', $header) === $this->digests[$relative]
            ? GeneratedHeader::matches($header) : null;
    }

    /** @param Sample $expected */
    private static function read(string $path, array $expected): ?string
    {
        $sample = SourceStat::capture($path);
        if ($sample !== $expected) {
            return null;
        }
        [$stream, $warning] = NativeCall::attempt(static fn() => fopen($path, 'rb'));
        if ($stream === false) {
            return null;
        }
        try {
            if ($warning !== null || SourceStat::opened($stream, $path, $expected['canonicalPath']) !== $sample) {
                return null;
            }
            [$header, $warning] = NativeCall::attempt(static fn() => self::prefix($stream, $expected['size']));
            if ($warning !== null || $header === null) {
                return null;
            }

            return SourceStat::opened($stream, $path, $expected['canonicalPath']) === $sample ? $header : null;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private static function prefix($stream, int $size): ?string
    {
        $header = stream_get_contents($stream, GeneratedHeader::BYTES);
        if ($header === false || \strlen($header) !== min($size, GeneratedHeader::BYTES)) {
            return null;
        }
        if ($size <= GeneratedHeader::BYTES && (fread($stream, 1) !== '' || !feof($stream))) {
            return null;
        }

        return $header;
    }
}
