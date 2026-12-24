<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Allow;

/**
 * The graph of permissions that name both layers exactly and are not marked
 * {@code allow_cycle}. A self-reference stays in whatever its mark: access
 * inside a layer needs no permission, so there is nothing to mark.
 */
final readonly class ExactDirections
{
    /**
     * @param array<string, list<string>> $graph Sorted sources with sorted targets; every target is a source too.
     * @param bool $complete Whether every unmarked permission is in the graph.
     */
    private function __construct(public array $graph, public bool $complete) {}

    /** @param list<AllowListEntry> $entries */
    public static function of(array $entries): self
    {
        /** @var array<string, array<string, true>> $sets */
        $sets = [];
        $complete = true;
        foreach ($entries as $entry) {
            $source = $entry->source->originalString();
            foreach ($entry->targets as $target) {
                if (!$entry->source->isExact() || !$target->target->isExact()) {
                    $complete = false;
                    continue;
                }
                $name = $target->target->originalString();
                if ($target->allowCycle && $name !== $source) {
                    continue;
                }
                $sets[$source][$name] = true;
                $sets[$name] ??= [];
            }
        }

        ksort($sets);
        $graph = [];
        foreach ($sets as $source => $targets) {
            $names = array_keys($targets);
            sort($names);
            $graph[$source] = $names;
        }

        return new self($graph, $complete);
    }
}
