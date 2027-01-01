<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Qualimetrix\Analysis\Policy\Architecture\Layer\Encapsulation;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;

/** Emit the same scalar records for admission, publication and answer verification. */
final readonly class AssignmentRows
{
    private const array KINDS = ['patterns', 'suffix', 'attributes', 'implements', 'extends', 'memberAttributes'];

    /** Capture reserves the decoder's pattern compilation before publication. */
    public function __construct(private ?MembershipWork $reader = null) {}

    /** @return iterable<list<mixed>> */
    public function metadata(DetachedAssignments $facts): iterable
    {
        $names = $facts->observedNames();
        $views = $facts->viewNames();
        yield ['assignments', \count($names), \count($views), \count($facts->entryCriteria()), $facts->maxReachWork()];
        foreach ($facts->entryCriteria() as $index => $clause) {
            yield ['entryPoint', $index, $clause['exclude'] !== null];
            yield from $this->membership($clause);
        }
        foreach ($names as $name) {
            yield ['observed', $name, isset($facts->edgeEnds[$name])];
            $context = $facts->context($name);
            if ($context !== null) {
                yield from $this->context($context);
            }
        }
        yield from EntryAssignments::records($facts->entryOutcomes());
        foreach ($views as $name) {
            yield from $this->view($facts, $name);
        }
    }

    /**
     * @param array<string,mixed> $context
     *
     * @return iterable<list<mixed>>
     */
    private function context(array $context): iterable
    {
        $lists = [
            $context['attributeFqns'], $context['interfaces'], $context['parentClasses'],
            $context['ancestryCuts']['parentChain'], $context['ancestryCuts']['interfaces'], $context['memberAttributeFqns'],
        ];
        yield ['context', $context['fqn'], $context['implicitStringableKnown'], $context['declarationAnalysed'], ...array_map(\count(...), $lists)];
        foreach ($lists as $list) {
            foreach ($list as $value) {
                yield ['value', $value];
            }
        }
    }

    /** @return iterable<list<mixed>> */
    private function view(DetachedAssignments $facts, string $name): iterable
    {
        $policy = $facts->policy($name);
        $metadata = $facts->metadata($name);
        yield [
            'view', $name, $policy['coverage'], $policy['acyclic'], $policy['provenAcyclic'], $policy['refines'],
            $metadata['provisional'], \count($policy['entries']), \count($policy['allow']), \count($policy['forbidReach']),
            \count($policy['requiredRoots']), \count($policy['requiredRootExceptions']), \count($policy['directionUses']),
        ];
        yield from $this->declarations($policy['entries'], $facts->definitions($name));
        yield from AssignmentAnswers::absorbed($metadata['absorbedBindings']);
        $names = array_column($policy['entries'], 'name');
        yield from $this->permissions($policy['allow'], $names);
        foreach ($policy['forbidReach'] as $index => $ban) {
            $this->names($names, 2);
            yield ['forbidReach', $index, $ban['name'], $ban['from'], $ban['to'], $ban['via']];
        }
        yield from AssignmentRoots::records($policy['requiredRoots'], $policy['requiredRootExceptions']);
        yield from AssignmentDirections::records($policy['directionUses']);
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param list<array<string,mixed>> $layers
     *
     * @return iterable<list<mixed>>
     */
    private function declarations(array $entries, array $layers): iterable
    {
        // A static declaration occupies one slot; each template occupies a contiguous run.
        $index = 0;
        foreach ($entries as $entry) {
            yield from $this->layer($entry);
            if ($entry['template'] === false) {
                ++$index;

                continue;
            }
            $start = $index;
            while (($layers[$index]['declaration'] ?? null) === $entry['name']) {
                ++$index;
            }
            yield from $this->instances($layers, $start, $index);
        }
    }

    /**
     * @param list<array<string,mixed>> $allow
     * @param list<string> $names
     *
     * @return iterable<list<mixed>>
     */
    private function permissions(array $allow, array $names): iterable
    {
        foreach ($allow as $entry) {
            $this->names($names, 1 + \count($entry['targets']));
            yield ['allow', $entry['source'], \count($entry['targets'])];
            foreach ($entry['targets'] as $target) {
                yield ['target', $target['target'], $target['allowCrossInstance'], $target['allowCycle'], $target['relations'] === null ? null : \count($target['relations'])];
                foreach ($target['relations'] ?? [] as $relation) {
                    yield ['value', $relation];
                }
            }
        }
    }

    /**
     * Any selector may name a template instance, which the decoder matches against every declaration.
     *
     * @param list<string> $names
     */
    private function names(array $names, int $selectors): void
    {
        foreach ($names as $name) {
            $this->reader?->compilation(\strlen($name), $selectors);
        }
    }

    /**
     * @param array<string,mixed> $entry
     *
     * @return iterable<list<mixed>>
     */
    private function layer(array $entry): iterable
    {
        yield [
            'entry', $entry['name'], $entry['template'], $entry['lifecycle'], $entry['exclude'] !== null,
            $entry['exposes'] === null ? null : \count($entry['exposes']),
            $entry['encapsulation'] ?? Encapsulation::Default->value,
        ];
        if ($entry['template'] === true) {
            $this->reader?->compilation(\strlen($entry['name']), 1);
        }
        yield from $this->membership($entry);
        foreach ($entry['exposes'] ?? [] as $value) {
            $this->reader?->compilation(\strlen($value), 1);
            yield ['value', $value];
        }
    }
    /**
     * @param array<string,mixed> $entry
     *
     * @return iterable<list<mixed>>
     */
    private function membership(array $entry): iterable
    {
        $passes = ($entry['template'] ?? false) === true ? 3 : 1;
        foreach ([$entry['membership'], $entry['exclude']] as $side) {
            if ($side === null) {
                continue;
            }
            yield ['criteria', $side['mode'], ...array_map(static fn(string $kind): int => \count($side[$kind]), self::KINDS)];
            foreach (self::KINDS as $kind) {
                foreach ($side[$kind] as $value) {
                    if ($kind === 'patterns') {
                        $this->reader?->compilation(\strlen($value), $passes);
                    }
                    yield ['value', $value];
                }
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $layers
     *
     * @return iterable<list<mixed>>
     */
    private function instances(array $layers, int $start, int $end): iterable
    {
        yield ['expansion', $end - $start];
        for ($i = $start; $i < $end; ++$i) {
            $layer = $layers[$i];
            yield ['instance', $layer['name']];
            foreach ([$layer['membership']['patterns'], $layer['exclude']['patterns'] ?? [], $layer['exposes'] ?? []] as $patterns) {
                foreach ($patterns as $pattern) {
                    $this->reader?->compilation(\strlen($pattern), 1);
                    yield ['value', $pattern];
                }
            }
        }
    }
}
