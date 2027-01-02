<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query;

use Closure;
use Generator;
use IteratorAggregate;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use Throwable;
use UnexpectedValueException;

/** Fixed questions trust the verified directory while the publication stays immutable. */
final class DirectDependencies
{
    /** @var list<Generator> */
    private array $active = [];

    /**
     * @param Closure(string,int,int):iterable<string> $records
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        private readonly Closure $records,
        private readonly Closure $checkpoint,
        private readonly int $maxEntries,
        private readonly int $maxBytes,
    ) {}

    /**
     * @param array{declarations:int,dependencies:int} $summary
     *
     * @return array<string,mixed>
     */
    public function ask(string $class, int $limit, array $summary): array
    {
        $resolve = static function (array $names, array $statuses, int $declarations, int $edges) use ($class, $limit, $summary): string {
            if ($declarations !== $summary['declarations'] || $edges !== $summary['dependencies']) {
                throw new UnexpectedValueException('Snapshot graph contradicts the summary.');
            }

            return (new QuestionNames($names, $statuses, $limit))->subject($class);
        };
        try {
            return GraphRecords::direct(
                $this->range(...),
                $resolve,
                $limit,
                $this->maxEntries,
                $this->maxBytes,
                $this->checkpoint,
            );
        } catch (Throwable $failure) {
            // Both the run and its nested graph slice can survive in retained exception traces.
            while (($cursor = array_pop($this->active)) !== null) {
                try {
                    $cursor->throw($failure);
                } catch (Throwable) {
                    // Finish unwinding outer cursors before propagating the original failure.
                    continue;
                }
            }
            throw $failure;
        }
    }

    /** @return iterable<list<mixed>> */
    private function range(string $section, int $first, int $count): iterable
    {
        $rows = ($this->records)($section, $first, $count);
        $cursor = $rows instanceof IteratorAggregate ? $rows->getIterator() : $rows;
        if ($cursor instanceof Generator) {
            $this->active[] = $cursor;
        }
        foreach ($cursor as $line) {
            yield RecordLine::decode($line);
        }
        if ($cursor instanceof Generator) {
            array_pop($this->active);
        }
    }
}
