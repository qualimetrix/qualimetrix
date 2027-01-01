<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Source\Header\HeaderClassifierInterface;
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
    private ?self $support = null;

    /**
     * @param array<string, Sample> $files
     * @param (Closure(string, string): bool)|null $admit
     * @param array<string, true> $links
     * @param (Closure(string): void)|null $lost
     */
    public function __construct(
        private readonly array $files,
        private readonly AbsolutePath $root,
        private readonly GeneratedFileFilterInterface $ordinary,
        private readonly ?Closure $admit = null,
        private readonly array $links = [],
        private readonly ?Closure $lost = null,
    ) {}

    /**
     * @param array<string, Sample> $files
     * @param array<string, true> $links
     * @param Closure(string, string): bool $admit
     * @param Closure(string): void $lost
     */
    public function support(array $files, array $links, Closure $admit, Closure $lost): void
    {
        $this->support = new self($files, $this->root, $this->ordinary, $admit, $links, $lost);
    }

    public function discardSupport(): void
    {
        $this->support = null;
    }

    public function isGenerated(SplFileInfo $file, ?string $published = null): ?bool
    {
        if (!$this->ordinary instanceof HeaderClassifierInterface) {
            return $this->customClassification($file, $published);
        }
        $input = $file->getPathname();
        $relative = $published ?? AbsolutePath::fromString($input)->tryRelativizeTo($this->root)?->value();
        if ($relative === null || !isset($this->files[$relative])) {
            return $this->fallback($file, $relative);
        }
        $expected = $this->files[$relative];
        $result = $this->claim($input, $relative) && $this->matchesRoute($input, $relative, $expected)
            ? $this->read($input, $relative, $expected)
            : [$this->ordinary->isGenerated($file), null];

        return $this->record($input, $relative, $result);
    }

    private function customClassification(SplFileInfo $file, ?string $published): ?bool
    {
        $classification = $this->ordinary->isGenerated($file);
        $support = $this->support;
        if ($support === null) {
            return $classification;
        }
        // A custom answer is final but supplies no proof for an additional winner.
        $input = $file->getPathname();
        if ($published === null && !str_starts_with($input, '/')) {
            return $classification;
        }
        $relative = $published ?? AbsolutePath::fromString($input)->tryRelativizeTo($this->root)?->value();
        if ($relative !== null && isset($support->files[$relative]) && $support->claim($input, $relative)) {
            $support->record($input, $relative, [$classification, null]);
        }

        return $classification;
    }

    /** @param array{?bool, ?string} $result */
    private function record(string $input, string $relative, array $result): ?bool
    {
        [$classification, $digest] = $result;
        if ($digest !== null) {
            $this->observations[$relative] = ['path' => $input, 'digest' => $digest];
        } elseif ($this->lost !== null) {
            ($this->lost)($classification === null
                ? 'The generated header could not be read or classified for a selected input.'
                : 'A generated header supporting assignment could not be verified.');
        }

        return $classification;
    }

    private function fallback(SplFileInfo $file, ?string $relative): ?bool
    {
        return $this->support === null ? $this->ordinary->isGenerated($file) : $this->support->isGenerated($file, $relative);
    }

    private function claim(string $input, string $relative): bool
    {
        $repeated = isset($this->observations[$relative]);
        if ((!$repeated || $this->lost !== null) && $this->admit !== null && !($this->admit)($input, $relative)) {
            return false;
        }
        $this->observations[$relative] = false;

        return !$repeated;
    }

    /** A recorded, unstable read is distinct from a refused reservation. */
    public function recorded(string $relative): bool
    {
        return isset($this->observations[$relative]);
    }

    /** @param (Closure(int): bool)|null $fund */
    public function verifiedClassification(string $relative, ?Closure $fund = null): ?bool
    {
        if (!isset($this->files[$relative])) {
            return $this->support?->verifiedClassification($relative, $fund);
        }
        $observation = $this->observations[$relative] ?? false;
        if ($observation === false) {
            return null;
        }
        $expected = $this->files[$relative];
        $length = min($expected['size'], HeaderClassifierInterface::BYTES);
        if ($fund !== null && !$fund($length)) {
            return null;
        }
        if ($this->matchesRoute($observation['path'], $relative, $expected)) {
            [$classification, $digest] = $this->read($observation['path'], $relative, $expected, $length);
            if ($digest === $observation['digest']) {
                return $classification;
            }
        }
        $this->observations[$relative] = false;

        return null;
    }

    /** @param Sample $expected */
    private function matchesRoute(string $path, string $relative, array $expected): bool
    {
        return SourceStat::capture($path) === $expected && SourceStat::observedLink($path) === isset($this->links[$relative]);
    }

    /**
     * The same bytes decide selection and supply the optional proof.
     *
     * @param Sample $expected
     *
     * @return array{?bool, ?string}
     */
    private function read(string $path, string $relative, array $expected, int $length = HeaderClassifierInterface::BYTES): array
    {
        \assert($this->ordinary instanceof HeaderClassifierInterface);
        [$header, $stable] = SourceStream::header($path, $expected, $length);
        if ($header === null) {
            return [null, null];
        }

        $stable = $stable && SourceStat::observedLink($path) === isset($this->links[$relative]);

        return [$this->ordinary->classifyHeader($header), $stable ? hash('sha256', $header) : null];
    }
}
