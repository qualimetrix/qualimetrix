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
     */
    public function __construct(
        private readonly array $files,
        private readonly AbsolutePath $root,
        private readonly GeneratedFileFilterInterface $ordinary,
        private readonly ?Closure $admit = null,
        private readonly array $links = [],
        private readonly bool $supporting = false,
    ) {}

    /**
     * @param array<string, Sample> $files
     * @param array<string, true> $links
     * @param Closure(string, string): bool $admit
     */
    public function support(array $files, array $links, Closure $admit): void
    {
        $this->support = new self($files, $this->root, $this->ordinary, $admit, $links, supporting: true);
    }

    public function discardSupport(): void
    {
        $this->support = null;
    }

    public function isGenerated(SplFileInfo $file, ?string $published = null): ?bool
    {
        if (!$this->ordinary instanceof HeaderClassifierInterface) {
            return $this->ordinary->isGenerated($file);
        }
        $input = $file->getPathname();
        $relative = $published ?? AbsolutePath::fromString($input)->tryRelativizeTo($this->root)?->value();
        if ($relative === null || !isset($this->files[$relative])) {
            return $this->fallback($file, $relative);
        }
        $expected = $this->files[$relative];
        if (!$this->claim($input, $relative) || !$this->matchesRoute($input, $relative, $expected)) {
            return $this->ordinary->isGenerated($file);
        }
        [$classification, $digest] = $this->read($input, $relative, $expected);
        if ($digest !== null) {
            $this->observations[$relative] = ['path' => $input, 'digest' => $digest];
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
        if ((!$repeated || $this->supporting) && $this->admit !== null && !($this->admit)($input, $relative)) {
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
