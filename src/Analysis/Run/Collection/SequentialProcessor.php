<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;
use Throwable;

/** Invocation-local processor, also used for fallback after partial dispatch. */
final readonly class SequentialProcessor
{
    /**
     * @param array<string, SourceVersionInterface> $versions
     * @param array<string, SourceSlot>|null $slots
     */
    public function __construct(
        private FileProcessorInterface $processor,
        private AbsolutePath $root,
        private array $versions,
        private ?array $slots,
    ) {}

    /** @return (callable(string, RelativePath): ?SourceRequest)|null */
    public function resolver(): ?callable
    {
        return $this->versions === [] && $this->slots === null ? null : $this->resolve(...);
    }

    private function resolve(string $original, ?RelativePath $expected): ?SourceRequest
    {
        $version = $expected === null ? null : ($this->versions[$expected->value()] ?? null);
        $slot = $this->slots[$original] ?? null;

        return $version === null && $slot === null ? null : new SourceRequest($version, $slot);
    }

    public function __invoke(SplFileInfo $file): FileProcessingResult
    {
        $expected = $this->versions === [] ? null : SourceReader::publishedPath($file, $this->root);
        $request = $expected === null && $this->slots === null ? null : $this->resolve($file->getPathname(), $expected);
        try {
            $result = $this->processor->process($file, $request);
        } catch (Throwable $exception) {
            return FileProcessingResult::failure(
                SourceReader::publishedPath($file, $this->root),
                $exception->getMessage(),
                request: $request,
            );
        }
        if ($expected !== null && !$expected->equals($result->filePath)) {
            throw new LogicException('Collection returned a different path for ' . $expected->value());
        }

        return $result;
    }
}
