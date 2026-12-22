<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;

/** Rebuild the final attempt independently of sorted reporting coverage. */
final class CollectionTerminals
{
    /** @var array<string, true> Successful parser inputs, even if inspection later failed. */
    public private(set) array $sources = [];
    /** @var array<string, string> */
    public private(set) array $terminals = [];
    /** @var array<string, true> */
    private array $removed = [];
    private int $ordinal = 0;
    private ?string $correlation = null;

    /** @param Closure(?string ...): bool $reserveRow */
    public function __construct(private readonly Closure $reserveRow) {}

    public function collect(CollectionEvidence $collection): bool
    {
        foreach ($collection->removedPaths as $path) {
            if (!($this->reserveRow)($path) || isset($this->removed[$path])) {
                return false;
            }
            $this->removed[$path] = true;
        }
        foreach ($collection->outcomes as $row) {
            if (!$this->record($row)) {
                return false;
            }
        }

        return $this->ordinal + \count($this->removed) === \count($collection->outcomes)
            && $this->inspect($collection);
    }

    private function record(SourceOutcome $row): bool
    {
        $slot = $row->slot;
        $path = $slot->publishedPath->value();
        if (!($this->reserveRow)($path, $slot->lexicalPath->value(), $slot->correlation, $slot->binding?->canonicalPath, $row->proof?->sha256)
            || !$row->isValid() || isset($this->terminals[$path])) {
            return false;
        }
        if (isset($this->removed[$path])) {
            $this->terminals[$path] = AnalysisFailureKind::Parse->value;

            return $row->failure === null;
        }

        return $this->survivor($row, $path);
    }

    private function survivor(SourceOutcome $row, string $path): bool
    {
        $this->correlation ??= $row->slot->correlation;
        if ($row->slot->ordinal !== $this->ordinal++ || $this->correlation !== $row->slot->correlation) {
            return false;
        }
        $this->terminals[$path] = $row->failure->value ?? 'analyzed';
        if ($row->failure === null) {
            $this->sources[$path] = true;
        }

        return true;
    }

    private function inspect(CollectionEvidence $collection): bool
    {
        foreach ($collection->inspectionFailures as $path) {
            if (!($this->reserveRow)($path) || isset($this->removed[$path]) || !isset($this->terminals[$path])) {
                return false;
            }
            if (isset($this->sources[$path])) {
                $this->terminals[$path] = AnalysisFailureKind::UnreadableFile->value;
            }
        }

        return true;
    }
}
