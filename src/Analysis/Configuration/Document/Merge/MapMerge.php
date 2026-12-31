<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Merge;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfigurationDiagnostic;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\MergePolicy;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedBareName;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedMap;

/** Entry order, deletion history and the effective children of a map. */
final class MapMerge
{
    /** @var list<array{path: list<string>, writer: Provenance, effective: bool, previous: list<Provenance>}> */
    public private(set) array $removals = [];

    /** @var list<ConfigurationDiagnostic> */
    public private(set) array $notices = [];

    /** @var list<Provenance> Map writers, including bare names, independent of record writers. */
    public private(set) array $retiredWriters = [];

    public function __construct(private readonly EmptyListOverrides $emptyOverrides) {}

    public function inheritHistory(self $prefix): void
    {
        $this->removals = $prefix->removals;
        $this->retiredWriters = $prefix->retiredWriters;
    }

    public static function containsRemoval(ResolvedMap $map): bool
    {
        return array_any($map->entries(), static fn($value): bool => $value instanceof EntryRemoval
            || ($value instanceof ResolvedMap && self::containsRemoval($value)));
    }

    /** @param Closure(NodeSchema, ?ResolvedValueInterface, ?ResolvedValueInterface): ?ResolvedValueInterface $fold */
    public function combine(NodeSchema $schema, ?ResolvedMap $lower, ResolvedMap $upper, Closure $fold): ?ResolvedMap
    {
        $entries = $lower === null ? [] : $upper->entriesKeptFrom($lower);
        foreach ($upper->entries() as $key => $value) {
            $prior = $entries[$key] ?? null;
            if ($value instanceof EntryRemoval) {
                $this->remove($value, $prior);
                unset($entries[$key]);
                continue;
            }
            $child = self::childSchema($schema, (string) $key, $prior, $value);
            $merged = $fold($child, $prior, $value);
            if ($merged === null) {
                unset($entries[$key]);
            } else {
                $entries[$key] = $merged;
            }
        }
        if ($entries === []) {
            if ($lower !== null) {
                array_push($this->retiredWriters, ...$lower->contributors());
            }
            return null;
        }

        return new ResolvedMap($entries, $lower === null ? $upper->contributors() : $upper->writersOver($lower));
    }

    private function remove(EntryRemoval $entry, ?ResolvedValueInterface $lower): void
    {
        $effective = $lower instanceof ResolvedMap;
        $writer = $entry->writer;
        $this->removals[] = ['path' => $entry->path, 'writer' => $writer, 'effective' => $effective, 'previous' => $lower?->contributors() ?? []];
        if ($lower instanceof ResolvedMap) {
            $this->emptyOverrides->forget($lower);
        } else {
            $this->notices[] = new ConfigurationDiagnostic(
                \sprintf('"%s" in %s: %s', implode('.', $entry->path), $writer->origin->describe(), $entry->notice),
                [$writer],
            );
        }
    }

    private static function childSchema(NodeSchema $schema, string $key, ?ResolvedValueInterface $prior, ResolvedValueInterface $value): NodeSchema
    {
        if ($schema->policy !== MergePolicy::ByName) {
            return $schema->fields[$key] ?? NodeSchema::opaque();
        }
        $child = $schema->entryForName($key);
        if ($child === null && (!$value instanceof ResolvedBareName || ($prior !== null && !$prior instanceof ResolvedBareName))) {
            throw new LogicException(\sprintf('No schema is declared for named entry "%s".', $key));
        }

        return $child ?? $schema;
    }
}
