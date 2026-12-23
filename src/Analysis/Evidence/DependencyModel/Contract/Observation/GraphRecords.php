<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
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
     *
     * @throws UnexpectedValueException
     */
    public static function decode(
        iterable $records,
        ExternalClassSpellingInterface $closed,
        int $maxEntries,
        int $maxBytes,
    ): GraphObservation {
        $stream = new GraphRecordStream($records, $maxEntries, $maxBytes);
        [$input, $statuses] = self::readInput($stream);
        try {
            $graph = GraphObservation::capture($input, $closed, $maxEntries, $maxBytes);
        } catch (RuntimeException $error) {
            throw new UnexpectedValueException('Graph spelling unavailable.', previous: $error);
        }
        if ($graph === null || $graph->statusByFold !== $statuses) {
            throw new UnexpectedValueException('Graph replay failed.');
        }

        return $graph;
    }

    /** @return array{GraphInputEvidence, array<string, string>} */
    private static function readInput(GraphRecordStream $stream): array
    {
        $counts = $stream->take('counts', 5);
        $declarations = DeclarationRecord::read($stream, $counts->number(1));
        $dependencies = [];
        $edges = $counts->number(2);
        for ($i = 0; $i < $edges; ++$i) {
            $dependencies[] = OccurrenceRecord::read($stream, $declarations);
        }
        [$canonical, $statuses] = $stream->nodes($counts->number(3));
        $lookups = $stream->lookups($counts->number(4));
        $stream->finish();

        return [new GraphInputEvidence($dependencies, $declarations, $canonical, $lookups), $statuses];
    }
}
