<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerReader;
use RuntimeException;
use UnexpectedValueException;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 * @phpstan-import-type Projection from OwnerReader
 */
final class StoredSnapshot
{
    public const int MAX_METRIC_ANSWER_BYTES = 536_870_912;

    private ?LoadedSnapshot $loaded = null;

    /**
     * @param Summary $summary
     * @param Closure():LoadedSnapshot $decode
     */
    public function __construct(
        public readonly array $summary,
        private readonly ImageSessionInterface $session,
        private ?Closure $decode,
        private readonly InstallLimits $limits,
    ) {}

    /**
     * @template T
     *
     * @param Closure(Closure(string,int):array<string,mixed>,Closure(string,string,int,?LoadedSnapshot):array<string,mixed>):T $question
     *
     * @return T
     */
    public function metrics(InstallLimits $limits, Closure $question): mixed
    {
        try {
            $reader = new MeasurementReader($this->session);

            return $question(
                static fn(string $subject, int $limit) => $reader->show($subject, $limit, $limits),
                static fn(string $key, string $level, int $limit, ?LoadedSnapshot $loaded) => $reader->rank($key, $level, $limit, $limits, $loaded),
            );
        } catch (RuntimeException $error) {
            throw SnapshotReadFailure::during('measurements', $error);
        }
    }

    /** @return Projection */
    public function joinView(string $view): array
    {
        try {
            $reader = new OwnerReader($this->ownerRange(...), $this->session->checkpoint(...), $this->limits->maxEntries, $this->limits->maxBytes);

            return $reader->read($view, $this->summary['views'], $this->graph()->assignments->observedNames());
        } catch (RuntimeException $error) {
            $this->session->release();
            throw SnapshotReadFailure::during('owners', $error);
        }
    }

    /** @param Closure(list<mixed>,int):void $accept */
    private function ownerRange(int $first, int $count, Closure $accept): void
    {
        RecordCursor::consume($this->session->recordRange('owners', $first, $count), static function (string $line) use ($accept): void {
            $accept(RecordLine::decode($line), \strlen($line));
        });
    }

    public function reserveMetricAnswer(int $bytes): void
    {
        if ($bytes > self::MAX_METRIC_ANSWER_BYTES) {
            throw new SnapshotReadFailure('Metric answer too large. Reduce --limit.');
        }
        try {
            $this->session->checkpoint($bytes);
        } catch (RuntimeException $error) {
            throw SnapshotReadFailure::during('metric answer', $error);
        }
    }

    /** A retained exception can keep this object alive through its trace arguments. */
    public function endQuestions(): void
    {
        $this->loaded = null;
        $this->decode = null;
    }

    /** Live reuse requires the entire assignment population before handoff. */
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
            throw SnapshotReadFailure::during('graph', $error);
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
