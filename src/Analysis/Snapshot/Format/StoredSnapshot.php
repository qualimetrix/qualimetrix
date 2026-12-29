<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use RuntimeException;
use UnexpectedValueException;

/** @phpstan-import-type Summary from SnapshotSelection */
final class StoredSnapshot
{
    private ?LoadedSnapshot $loaded = null;

    /**
     * @param Summary $summary
     * @param Closure():LoadedSnapshot $decode
     */
    public function __construct(
        public readonly array $summary,
        private readonly ImageSessionInterface $session,
        private ?Closure $decode,
    ) {}

    /** Live reuse and comparison require the entire assignment population before handoff. */
    public function admit(): LoadedSnapshot
    {
        $loaded = $this->load();
        if ($loaded->assignments instanceof StoredViews) {
            $loaded->assignments->admit();
        }

        return $loaded;
    }

    public function graph(): LoadedSnapshot
    {
        try {
            return $this->load();
        } catch (RuntimeException $error) {
            throw new SnapshotReadFailure('Cannot read snapshot graph.', previous: $error);
        }
    }

    private function load(): LoadedSnapshot
    {
        if ($this->loaded !== null) {
            return $this->loaded;
        }
        $decode = $this->decode ?? throw new SnapshotReadFailure('Snapshot graph loading already failed.');
        $this->decode = null;
        try {
            $loaded = $decode();
            $this->checkGraph($loaded);

            return $this->loaded = $loaded;
        } finally {
            if ($this->loaded === null) {
                $this->session->release();
            }
        }
    }

    private function checkGraph(LoadedSnapshot $loaded): void
    {
        if ($this->summary['files'] !== \count($loaded->roster['analyzedFiles'])
            || $this->summary['declarations'] !== \count($loaded->graph->input->declarations)
            || $this->summary['dependencies'] !== \count($loaded->graph->input->dependencies)
            || \count($this->summary['failures']) !== \count($loaded->roster['failures'])) {
            throw new UnexpectedValueException('Snapshot graph contradicts the summary.');
        }
        foreach ($loaded->roster['failures'] as $index => [$path, $code]) {
            if ($this->summary['failures'][$index] !== [$code, $path]) {
                throw new UnexpectedValueException('Snapshot failures contradict the summary.');
            }
        }
    }
}
