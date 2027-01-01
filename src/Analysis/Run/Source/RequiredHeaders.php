<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source;

use Closure;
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
    /** @var array<string, array{path:string, digest:string}|false> False permanently withholds proof. */
    private array $observations = [];

    /**
     * @param array<string, Sample> $files
     * @param (Closure(string, string): bool)|null $admit
     */
    public function __construct(
        private readonly array $files,
        private readonly AbsolutePath $root,
        private readonly GeneratedFileFilterInterface $ordinary,
        private readonly ?Closure $admit = null,
    ) {}

    public function isGenerated(SplFileInfo $file, ?string $published = null): ?bool
    {
        $input = $file->getPathname();
        $relative = $published ?? AbsolutePath::fromString($input)->tryRelativizeTo($this->root)?->value();
        if ($relative === null || !isset($this->files[$relative])) {
            return $this->ordinary->isGenerated($file);
        }
        $expected = $this->files[$relative];
        if (!$this->claim($input, $relative) || !self::matchesRoute($input, $expected)) {
            return $this->ordinary->isGenerated($file);
        }
        [$classification, $digest] = self::read($input, $expected);
        if ($digest !== null) {
            $this->observations[$relative] = ['path' => $input, 'digest' => $digest];
        }

        return $classification;
    }

    private function claim(string $input, string $relative): bool
    {
        $repeated = isset($this->observations[$relative]);
        if (!$repeated && $this->admit !== null && !($this->admit)($input, $relative)) {
            return false;
        }
        $this->observations[$relative] = false;

        return !$repeated;
    }

    public function verifiedClassification(string $relative): ?bool
    {
        $observation = $this->observations[$relative] ?? false;
        if ($observation === false) {
            return null;
        }
        $expected = $this->files[$relative];
        if (self::matchesRoute($observation['path'], $expected)) {
            [$classification, $digest] = self::read($observation['path'], $expected);
            if ($digest === $observation['digest']) {
                return $classification;
            }
        }
        $this->observations[$relative] = false;

        return null;
    }

    /** @param Sample $expected */
    private static function matchesRoute(string $path, array $expected): bool
    {
        return SourceStat::capture($path) === $expected && SourceStat::observedLink($path) === false;
    }

    /**
     * The same bytes decide selection and supply the optional proof.
     *
     * @param Sample $expected
     *
     * @return array{?bool, ?string}
     */
    private static function read(string $path, array $expected): array
    {
        [$stream, $warning] = NativeCall::attempt(static fn() => fopen($path, 'rb'));
        if ($stream === false) {
            return [null, null];
        }
        try {
            $before = SourceStat::opened($stream, $path, $expected['canonicalPath']);
            if ($before === false) {
                return [null, null];
            }
            [$header, $readWarning] = NativeCall::attempt(static fn() => fread($stream, GeneratedHeader::BYTES));
            if ($header === false) {
                return [null, null];
            }
            $stable = $warning === null && $readWarning === null && $before === $expected
                && self::complete($stream, $header, $path, $expected);

            return [GeneratedHeader::matches($header), $stable ? hash('sha256', $header) : null];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param Sample $expected
     */
    private static function complete($stream, string $header, string $path, array $expected): bool
    {
        $size = $expected['size'];
        if (\strlen($header) !== min($size, GeneratedHeader::BYTES)) {
            return false;
        }
        if ($size <= GeneratedHeader::BYTES) {
            [$end, $warning] = NativeCall::attempt(static fn() => fread($stream, 1));
            if ($warning !== null || $end !== '' || !feof($stream)) {
                return false;
            }
        }

        return SourceStat::opened($stream, $path, $expected['canonicalPath']) === $expected
            && SourceStat::observedLink($path) === false;
    }
}
