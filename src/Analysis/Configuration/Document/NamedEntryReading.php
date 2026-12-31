<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Configuration\Document\Merge\EntryRemoval;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedBareName;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedMap;

/** Reads each named entry whatever became of its siblings, while retaining a bare but authored name. */
final class NamedEntryReading
{
    /**
     * The map a bare scalar states whole, or null when the node is not written that way.
     *
     * @param Closure(NodeSchema, AuthoredNode, ReadingContext): ?ResolvedValueInterface $read
     */
    public static function whole(NodeSchema $schema, AuthoredNode $node, ReadingContext $at, Closure $read): ?ResolvedMap
    {
        $name = $schema->map->wholeEntry;
        if ($name === null || $schema->entry === null || $node->shape !== AuthoredShape::Scalar || $node->isUnwritten()) {
            return null;
        }
        $value = $read($schema->entry, $node, $at->atCanonicalPath([...$at->canonicalPath, $name]));

        return $value === null ? null : new ResolvedMap([$name => $value], [$at->provenance($node)], whole: true);
    }

    /**
     * @param Closure(NodeSchema, AuthoredNode, ReadingContext): ?ResolvedValueInterface $read
     *
     * @return array<string, ResolvedValueInterface>
     */
    public static function entries(NodeSchema $schema, AuthoredNode $node, ReadingContext $at, WrittenNames $names, Closure $read): array
    {
        $vocabulary = WrittenNames::vocabulary($schema, $at);
        $fixed = $vocabulary?->isFixed() === true ? KeyClaims::of($vocabulary->fixedNames(), $at) : null;
        $entries = [];
        IndependentRefusals::each($node->children, static function (AuthoredNode $child, int|string $writtenKey) use ($schema, $at, $names, $read, $vocabulary, $fixed, &$entries): void {
            $written = (string) $writtenKey;
            $name = $names->nameOf($written, $child, $at, $vocabulary, $fixed);
            $entries[$name] = self::read($schema, $name, $written, $child, $at, $read);
        });

        return $entries;
    }

    /** @param Closure(NodeSchema, AuthoredNode, ReadingContext): ?ResolvedValueInterface $read */
    public static function read(NodeSchema $schema, string $name, string $written, AuthoredNode $child, ReadingContext $at, Closure $read): ResolvedValueInterface
    {
        if ($schema->map->removalNotice !== null && $child->scalar === false) {
            return self::removal($at->child($written, $name, $child), $child, $schema->map->removalNotice);
        }
        $childAt = $at->child($written, $written, $child);
        $entrySchema = $schema->entryForName($name);
        if ($entrySchema === null && !self::bare($child)) {
            throw $childAt->refusal(\sprintf('No value schema is declared for named entry "%s".', $written));
        }
        $value = $child->isUnwritten() || $entrySchema === null
            ? null : $read($entrySchema, $child, $at->child($written, $name, $child));
        return $value ?? new ResolvedBareName([$childAt->provenance($child)]);
    }

    private static function bare(AuthoredNode $child): bool
    {
        return $child->isUnwritten()
            || (($child->shape === AuthoredShape::Mapping || $child->shape === AuthoredShape::EmptyCollection) && $child->children === []);
    }

    private static function removal(ReadingContext $at, AuthoredNode $child, string $notice): EntryRemoval
    {
        if ($at->insideList) {
            throw $at->refusal('A named entry inside a list has no inherited record to remove.');
        }

        return new EntryRemoval($at->canonicalPath, $at->provenance($child), $notice);
    }
}
