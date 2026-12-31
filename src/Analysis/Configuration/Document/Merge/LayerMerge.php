<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Merge;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfigurationDiagnostic;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\MergePolicy;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedBareName;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedList;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedMap;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedOpaque;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedScalar;

/**
 * Phase 2: folds one layer's read value over everything below it, by the
 * policy each node declares. An absent value on either side leaves the other
 * standing — that is all `~` means once phase 1 has dropped it. A named entry
 * written without a body is absent in the same sense, except that it stands
 * when no layer gave the name a body.
 */
final class LayerMerge
{
    public readonly MapMerge $maps;

    private EmptyListOverrides $emptyOverrides;

    public function __construct()
    {
        $this->emptyOverrides = new EmptyListOverrides();
        $this->maps = new MapMerge($this->emptyOverrides);
    }

    public function merge(NodeSchema $schema, ?ResolvedValueInterface $lower, ?ResolvedValueInterface $upper): ?ResolvedValueInterface
    {
        if ($upper === null) {
            return $lower;
        }
        if ($upper instanceof ResolvedBareName) {
            return $lower instanceof ResolvedBareName ? $lower->writtenAgainBy($upper) : ($lower ?? $upper);
        }
        if ($lower === null || $lower instanceof ResolvedBareName) {
            return $this->initial($schema, $upper) ?? $lower;
        }

        return $this->mergeBodies($schema, $lower, $upper);
    }

    /**
     * Report surviving list overrides and each ineffective removal.
     *
     * @return list<ConfigurationDiagnostic>
     */
    public function diagnostics(): array
    {
        return [...$this->emptyOverrides->diagnostics(), ...$this->maps->notices];
    }

    /** Two written bodies, folded by the node's policy. */
    private function mergeBodies(NodeSchema $schema, ResolvedValueInterface $lower, ResolvedValueInterface $upper): ?ResolvedValueInterface
    {
        return match ($schema->policy) {
            MergePolicy::LastWriterWins => self::lastWriterWins($lower, $upper),
            MergePolicy::DeepMerge, MergePolicy::ByName => $this->maps->combine($schema, self::map($lower), self::map($upper), $this->merge(...)),
            MergePolicy::Replace => $this->replace($schema, self::list($lower), self::list($upper)),
            MergePolicy::Accumulate => self::accumulate(self::list($lower), self::list($upper)),
            MergePolicy::PerLayer => new ResolvedOpaque([...self::opaque($lower)->contributions(), ...self::opaque($upper)->contributions()]),
        };
    }

    private static function lastWriterWins(ResolvedValueInterface $lower, ResolvedValueInterface $upper): ResolvedScalar
    {
        if (!$lower instanceof ResolvedScalar || !$upper instanceof ResolvedScalar) {
            throw self::mismatch($upper);
        }

        return new ResolvedScalar($upper->value, $upper->provenance, [...$lower->writes(), ...$upper->writes()]);
    }

    /** Even a first contribution can contain a removal several maps down. */
    private function initial(NodeSchema $schema, ResolvedValueInterface $upper): ?ResolvedValueInterface
    {
        return $upper instanceof ResolvedMap && MapMerge::containsRemoval($upper)
            ? $this->maps->combine($schema, null, $upper, $this->merge(...))
            : $upper;
    }

    private function replace(NodeSchema $schema, ResolvedList $lower, ResolvedList $upper): ResolvedList
    {
        $result = new ResolvedList($upper->items(), $upper->contributors(), [...$lower->writes(), ...$upper->writes()]);
        $this->emptyOverrides->considerReplacement($lower, $upper, $result, $schema->wording->emptyOverrideNotice);
        return $result;
    }

    private static function accumulate(ResolvedList $lower, ResolvedList $upper): ResolvedList
    {
        $items = $lower->items();
        $seen = [];
        foreach ($items as $item) {
            $seen[serialize($item->plain())] = true;
        }

        foreach ($upper->items() as $item) {
            $key = serialize($item->plain());
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $items[] = $item;
            }
        }

        return new ResolvedList($items, [...$lower->contributors(), ...$upper->contributors()], [...$lower->writes(), ...$upper->writes()]);
    }

    private static function map(ResolvedValueInterface $value): ResolvedMap
    {
        return $value instanceof ResolvedMap ? $value : throw self::mismatch($value);
    }

    private static function list(ResolvedValueInterface $value): ResolvedList
    {
        return $value instanceof ResolvedList ? $value : throw self::mismatch($value);
    }

    private static function opaque(ResolvedValueInterface $value): ResolvedOpaque
    {
        return $value instanceof ResolvedOpaque ? $value : throw self::mismatch($value);
    }

    private static function mismatch(ResolvedValueInterface $value): LogicException
    {
        return new LogicException(\sprintf('Phase 1 produced a %s where the schema declares another node kind.', $value::class));
    }
}
