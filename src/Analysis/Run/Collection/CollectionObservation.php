<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Core\Path\AbsolutePath;
use Random\RandomException;
use SplFileInfo;

/** One-shot coordinator state. A null result means the roster could not be verified. */
final class CollectionObservation
{
    /** @var list<SourceOutcome>|null */
    public private(set) ?array $outcomes = null;
    private bool $started = false;

    /** @var array<string, SourceSlot>|null */
    private ?array $slots = null;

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
        try {
            $correlation = random_bytes(16);
        } catch (RandomException) {
            return null;
        }
        $slots = [];
        foreach ($files as $index => $file) {
            $key = $file->getPathname();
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
        if ($slots === null || !array_is_list($results) || \count($results) !== \count($slots)) {
            return;
        }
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
