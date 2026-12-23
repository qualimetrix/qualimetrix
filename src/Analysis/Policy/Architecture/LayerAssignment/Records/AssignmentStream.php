<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentPatterns;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use UnexpectedValueException;
use ValueError;

final class AssignmentStream implements AssignmentRecordsInterface
{
    /** @return iterable<list<mixed>> */
    public function encode(AssignmentEvidence $facts): iterable
    {
        foreach (self::rows($facts) as $record) {
            yield $record;
        }
    }

    /** @return iterable<list<mixed>> */
    private static function rows(AssignmentEvidence $facts): iterable
    {
        if (!$facts instanceof DetachedAssignments) {
            throw new UnexpectedValueException('Expected detached assignment evidence.');
        }
        $names = $facts->observedNames();
        $views = $facts->viewNames();
        yield ['assignments', \count($names), \count($views)];
        foreach ($names as $name) {
            yield ['observed', $name, $facts->edgeEndOnly($name)];
            $context = $facts->context($name);
            if ($context !== null) {
                yield from ContextRecords::encode($context);
            }
        }
        foreach ($views as $name) {
            yield from ViewRecords::encode($facts, $name);
        }
        foreach ($facts->assignments() as $row) {
            yield from self::answer($row);
        }
    }

    /** @param iterable<mixed> $records */
    public function decode(iterable $records, int $maxEntries, int $maxBytes): DetachedAssignments
    {
        try {
            return AssignmentPatterns::evaluate(static fn(): DetachedAssignments => self::restore(
                new AssignmentInput($records, new AssignmentWork($maxEntries, $maxBytes)),
            )) ?? throw new UnexpectedValueException('Invalid assignment evidence.');
        } catch (InvalidArgumentException|ValueError) {
            throw new UnexpectedValueException('Invalid assignment evidence.');
        }
    }

    private static function restore(AssignmentInput $input): DetachedAssignments
    {
        [, $names, $count] = $input->read('assignments', 2);
        $names = $input->number($names);
        $count = $input->number($count);
        [$contexts, $ends, $declarations] = ContextRecords::observed($input, $names, $count);
        $views = [];
        for ($i = 0; $i < $count; ++$i) {
            [$name, $view] = ViewRecords::decode($input, $declarations, $names);
            AssignmentInput::fresh($views, $name);
            $views[$name] = $view;
        }
        $parents = array_map(static fn($view): ?string => $view->policy['refines'], $views);
        self::refinements($parents);
        $facts = new DetachedAssignments($contexts, $ends, $views);
        $facts->validate(static function (array $row) use ($input): void {
            foreach (self::answer($row) as $expected) {
                $input->expect($expected);
            }
        });
        $input->finish();

        return $facts;
    }

    /** @param array<string,string|null> $parents */
    private static function refinements(array $parents): void
    {
        $done = [];
        foreach ($parents as $name => $parent) {
            $path = [$name => true];
            while ($parent !== null && !isset($done[$parent])) {
                AssignmentInput::fresh($path, $parent);
                AssignmentInput::same(\array_key_exists($parent, $parents), true);
                $path[$parent] = true;
                $parent = $parents[$parent];
            }
            $done += $path;
        }
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return iterable<list<mixed>>
     */
    private static function answer(array $row): iterable
    {
        yield ['assignment', $row['observedName'], $row['viewName'], $row['edgeEndOnly']];
        foreach (['matches', 'established'] as $kind) {
            foreach ($row[$kind] as $match) {
                yield [$kind, $match['layerName'], $match['ownsItsPatterns']];
                foreach ($match['matchedCriteria'] as $criterion) {
                    yield ['criterion', $criterion['kind'], $criterion['value']];
                }
            }
        }
        foreach ($row['shadowVerdicts'] as $shadow) {
            yield ['shadow', $shadow['earlier'], $shadow['later'], $shadow['exemption']];
        }
        foreach (['excluded', 'undecided', 'unansweredExcludes', 'contenders', 'chainStopsAt'] as $kind) {
            foreach ($row[$kind] as $name) {
                yield [$kind, $name];
            }
        }
    }
}
