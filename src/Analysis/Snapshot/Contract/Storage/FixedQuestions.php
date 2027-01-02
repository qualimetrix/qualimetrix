<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Format\StoredSnapshot;
use Qualimetrix\Analysis\Snapshot\Query\DirectDependencies;
use Qualimetrix\Analysis\Snapshot\Query\MetricQuestions;
use RuntimeException;

/**
 * One held version, available only inside CurrentSnapshot::questions().
 *
 * @phpstan-import-type Summary from SnapshotSelection
 */
final class FixedQuestions
{
    /** @var Summary */
    public readonly array $summary;

    private function __construct(
        private ?StoredSnapshot $stored,
        private readonly InstallLimits $limits,
        private readonly ImageSessionInterface $session,
    ) {
        $this->summary = $this->image()->summary;
    }

    private function __clone() {}

    /**
     * @internal
     *
     * @template T
     *
     * @param Closure(self): T $read
     *
     * @return T
     */
    public static function during(StoredSnapshot $stored, InstallLimits $limits, ImageSessionInterface $session, Closure $read): mixed
    {
        $questions = new self($stored, $limits, $session);
        try {
            return $read($questions);
        } finally {
            $questions->stored = null;
            $stored->endQuestions();
        }
    }

    private function image(): StoredSnapshot
    {
        return $this->stored ?? throw new LogicException('Snapshot question scope has ended.');
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    public function ask(string $question, array $arguments, int $limit): array
    {
        $stored = $this->image();
        if ($question === 'deps' && ($arguments['depth'] ?? 1) === 1 && !isset($arguments['kind']) && !isset($arguments['groupBy'])) {
            $direct = new DirectDependencies(
                $this->session->recordRange(...),
                $this->session->checkpoint(...),
                $this->limits->maxEntries,
                $this->limits->maxBytes,
            );
            try {
                return $direct->ask($arguments['class'], $limit, $this->summary);
            } catch (RuntimeException $error) {
                throw SnapshotReadFailure::during('graph', $error);
            }
        }

        return (new SnapshotSelection($this->summary, $stored))->ask($question, $arguments, $limit);
    }

    /** @return array<string,mixed> */
    public function metricShow(string $subject, int $limit): array
    {
        return self::prepareShow($subject, $limit)($this);
    }

    /**
     * @param array{key:string, level:string, minimum:?string, consumers:?string, marked:?string} $criteria
     *
     * @return array<string,mixed>
     */
    public function metricRank(array $criteria, int $limit): array
    {
        return self::prepareRank($criteria, $limit)($this);
    }

    /**
     * @internal
     *
     * @return Closure(self): array<string,mixed>
     */
    public static function prepareShow(string $subject, int $limit): Closure
    {
        $question = MetricQuestions::show($subject, $limit);

        return static fn(self $scope): array => $scope->metrics($question);
    }

    /**
     * @internal Validate single-question requests before opening the image.
     *
     * @param array{key:string, level:string, minimum:?string, consumers:?string, marked:?string} $criteria
     *
     * @return Closure(self): array<string,mixed>
     */
    public static function prepareRank(array $criteria, int $limit): Closure
    {
        $question = MetricQuestions::rank($criteria, $limit);

        return static fn(self $scope): array => $scope->metrics($question);
    }

    /** @return array<string,mixed> */
    private function metrics(MetricQuestions $question): array
    {
        $stored = $this->image();

        return $stored->metrics($this->limits, fn($show, $rank) => $question->answer($show, $rank, $stored, $this->session->checkpoint(...)));
    }

    public function reserve(int $bytes): void
    {
        $this->image()->reserveMetricAnswer($bytes);
    }
}
