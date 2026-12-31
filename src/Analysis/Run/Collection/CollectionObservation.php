<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use Exception;
use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

/** One-shot coordinator state. A null result means the roster could not be verified. */
final class CollectionObservation
{
    /** @var list<SourceOutcome>|null */
    public private(set) ?array $outcomes = null;
    /** @var array<string, SourceOutcome> */
    public private(set) array $requestedOutcomes = [];
    private bool $started = false;
    private int $inputCount = 0;

    /** @var array<string, SourceSlot>|null */
    private ?array $slots = null;

    /** @param array<string, true> $requestedSources */
    public function __construct(
        private readonly bool $observeRoster = true,
        private readonly array $requestedSources = [],
    ) {}

    /**
     * @param list<SplFileInfo> $files
     *
     * @return array<string, SourceSlot>|null
     */
    public function begin(array $files, AbsolutePath $root): ?array
    {
        if ($this->started) {
            throw new LogicException('Collection observation cannot be reused.');
        }
        $this->started = true;
        $this->inputCount = \count($files);
        try {
            $correlation = random_bytes(16);
        } catch (Exception) {
            return null;
        }
        $slots = [];
        foreach ($files as $index => $file) {
            $key = $file->getPathname();
            if (!$this->observeRoster && !isset($this->requestedSources[$key])) {
                continue;
            }
            if (isset($slots[$key])) {
                return null;
            }
            $slots[$key] = SourceReader::capture($correlation, $index, $file, $root);
        }

        return $this->slots = $slots;
    }

    /** @param array<int, FileProcessingResult> $results */
    public function finish(array $results): void
    {
        $slots = $this->slots;
        $this->slots = null;
        if ($slots === null || !array_is_list($results) || \count($results) !== $this->inputCount) {
            return;
        }
        foreach ($this->requestedSources as $key => $_) {
            $slot = $slots[$key] ?? null;
            if ($slot !== null) {
                $outcome = self::verified($slot, $results[$slot->ordinal]);
                if ($outcome !== null) {
                    $this->requestedOutcomes[$key] = $outcome;
                }
            }
        }
        if ($this->observeRoster) {
            $this->finishRoster($slots, $results);
        }
    }

    /**
     * @param array<string, SourceSlot> $slots
     * @param list<FileProcessingResult> $results
     */
    private function finishRoster(array $slots, array $results): void
    {
        $outcomes = [];
        foreach ($slots as $slot) {
            $result = $results[$slot->ordinal];
            $outcome = self::verified($slot, $result);
            if ($outcome === null) {
                return;
            }
            $outcomes[] = $outcome;
        }
        $this->outcomes = $outcomes;
    }

    private static function verified(SourceSlot $slot, FileProcessingResult $result): ?SourceOutcome
    {
        $outcome = $result->observation;
        if ($outcome === null || !$slot->matches($outcome->slot) || !$slot->publishedPath->equals($result->filePath)) {
            return null;
        }
        $failure = $result->isSuccessful() ? null : $result->failureKind();

        return $outcome->failure === $failure && $outcome->isValid() ? $outcome : null;
    }
}
