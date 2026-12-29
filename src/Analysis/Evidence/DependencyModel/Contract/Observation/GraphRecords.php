<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\DeclarationRecord;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\GraphRecordStream;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\OccurrenceRecord;
use RuntimeException;
use UnexpectedValueException;

/** Positional graph facts in encounter order, before canonicalization and projection. */
final class GraphRecords
{
    /** @return iterable<list<mixed>> */
    public static function encode(GraphObservation $graph): iterable
    {
        $input = $graph->input;
        yield ['counts', \count($input->declarations), \count($input->dependencies), \count($input->canonicalByFold), \count($input->lookups)];
        $positions = [];
        foreach ($input->declarations as $index => $fact) {
            $positions[$fact->declaration->toCanonical()] = $index;
            yield DeclarationRecord::encode($fact);
        }
        foreach ($input->dependencies as $edge) {
            $source = $positions[$edge->source->toCanonical()] ?? throw new UnexpectedValueException('Missing graph declaration.');
            yield OccurrenceRecord::encode($edge, $source);
        }
        unset($positions);
        foreach ($input->canonicalByFold as $fold => $winner) {
            yield ['node', $fold, $winner, $graph->statusByFold[$fold]];
        }
        foreach ($input->lookups as [$name, $answer]) {
            yield ['lookup', $name, $answer];
        }
    }

    /**
     * @param iterable<mixed> $records
     * @param (Closure(int):void)|null $checkpoint Imminent allocation in bytes, or zero to check current usage.
     *
     * @throws UnexpectedValueException
     */
    public static function decode(
        iterable $records,
        ExternalClassSpellingInterface $closed,
        int $maxEntries,
        int $maxBytes,
        ?Closure $checkpoint = null,
    ): GraphObservation {
        $growth = $checkpoint === null ? null : new GraphGrowth($checkpoint);
        $stream = new GraphRecordStream($records, $maxEntries, $maxBytes, $growth);
        [$input, $statuses] = self::readInput($stream);
        $graph = GraphObservation::capture($input, self::storedAnswers($closed), $maxEntries, $maxBytes, $checkpoint);
        $growth?->check();
        if ($graph === null || $graph->statusByFold !== $statuses) {
            throw new UnexpectedValueException('Graph replay failed.');
        }

        return $graph;
    }

    private static function storedAnswers(ExternalClassSpellingInterface $closed): ExternalClassSpellingInterface
    {
        return new class ($closed) implements ExternalClassSpellingInterface {
            public function __construct(private readonly ExternalClassSpellingInterface $closed) {}

            public function declaredSpelling(string $className): ?string
            {
                try {
                    return $this->closed->declaredSpelling($className);
                } catch (RuntimeException $error) {
                    throw new UnexpectedValueException('Graph spelling unavailable.', previous: $error);
                }
            }
        };
    }

    /** @return array{GraphInputEvidence, array<string, string>} */
    private static function readInput(GraphRecordStream $stream): array
    {
        $counts = $stream->take('counts', 5);
        $declarations = DeclarationRecord::read($stream, $counts->number(1));
        $dependencies = [];
        $edges = $counts->number(2);
        for ($i = 0; $i < $edges; ++$i) {
            $edge = OccurrenceRecord::read($stream, $declarations);
            $stream->growth?->append($i);
            $dependencies[] = $edge;
        }
        [$canonical, $statuses] = $stream->nodes($counts->number(3));
        $lookups = $stream->lookups($counts->number(4));
        $stream->finish();

        return [new GraphInputEvidence($dependencies, $declarations, $canonical, $lookups), $statuses];
    }
}
