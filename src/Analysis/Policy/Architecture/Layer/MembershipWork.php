<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;

/** Counts duplicate predicates and both sides even when evaluation short-circuits. */
final readonly class MembershipWork
{
    private const int DECLARATION_BYTES = 1_048_576;

    public function __construct(private AssignmentWork $work) {}

    /** Local allowance: one pathological spelling must not consume the next declaration's work. */
    public static function forDeclaration(int $entries, int $length): self
    {
        $work = AssignmentWork::forPlacement($entries, self::DECLARATION_BYTES);
        $work->bytes($length, 16);
        $work->checkMemory(16 * $length + 8192);

        return new self($work);
    }

    /** A local refusal still consumed work from the enclosing direction audit. */
    public function includeDeclaration(?self $scan, int $entries): void
    {
        $this->work->reserve($entries - ($scan->work->entries ?? 0));
        $this->work->bytes(self::DECLARATION_BYTES - ($scan->work->bytes ?? 0));
    }

    public function placementStep(int $length, int $owners): void
    {
        $this->work->reserve(1, upcoming: 8192 + AssignmentWork::growth($owners));
        $this->work->bytes($length, 6);
    }

    public static function ancestryOperands(MembershipSpec $spec): int
    {
        $count = \count($spec->implements) + \count($spec->extends);
        if ($spec->exclude !== null) {
            $count += \count($spec->exclude->implements) + \count($spec->exclude->extends);
        }

        return $count;
    }

    public function criteria(MembershipSpec $spec, int $repetitions): void
    {
        foreach ([$spec, $spec->exclude] as $side) {
            if ($side === null) {
                continue;
            }
            $this->work->reserve(\count($side->namedTypes), 8);
            foreach ($side->namedTypes as $type) {
                $this->work->bytes(\strlen($type->fqn), 7);
                $this->provenance($type->provenance);
            }
        }
        $this->scan($spec, $repetitions);
    }

    /** A prepared layer uses literal comparisons directly. Regex cache misses can still compile. */
    public function layer(LayerDefinition $layer): void
    {
        $this->comparisons($layer->membership, 1, 0);
    }

    /** Include the initial validation and splitting of patterns in an independent scan. */
    public function scan(MembershipSpec $spec, int $repetitions): void
    {
        $this->comparisons($spec, $repetitions, min(1, $repetitions));
    }

    private function comparisons(MembershipSpec $spec, int $repetitions, int $preparations): void
    {
        foreach ([$spec, $spec->exclude] as $side) {
            if ($side === null) {
                continue;
            }
            // Stringable uncertainty can require a second scan of these two lists.
            $this->work->reserve(\count($side->extends) + \count($side->implements), $repetitions);
            foreach ([$side->patterns, $side->suffix, $side->attributes, $side->memberAttributes, $side->extends, $side->implements] as $values) {
                $this->work->reserve(\count($values), $repetitions);
                foreach ($values as $value) {
                    $this->work->bytes(\strlen($value));
                }
            }
            foreach ($side->patterns as $pattern) {
                $this->pattern($pattern, $repetitions, $preparations);
            }
        }
    }

    private function pattern(string $pattern, int $repetitions, int $preparations): void
    {
        $length = \strlen($pattern);
        if (CapturePattern::needsRegex($pattern)) {
            $this->compilation($length, $repetitions);

            return;
        }
        // Validation and template splitting compile once. Each comparison charges the pattern's
        // length; the entry reserved above bounds its few passes over the pattern and the name.
        $this->compilation($length, $preparations);
        $this->work->bytes($length, $repetitions);
    }

    private function provenance(Provenance $provenance): void
    {
        // The occurrence embeds the JSON path in another JSON string. Allow six
        // bytes per input byte, a second escape and the intermediate encoding.
        $this->work->bytes(512);
        foreach ($provenance->path ?? [] as $segment) {
            $this->work->reserve(1);
            $this->work->bytes(64);
            $this->work->bytes(\strlen($segment), 24);
        }
        // Repeated identities compare serialized provenance, including importers.
        for ($origin = $provenance->origin; $origin !== null; $origin = $origin->importer()) {
            $this->work->reserve(1);
            $this->work->bytes(1024);
            $this->work->bytes(\strlen($origin->locator() ?? ''), 3);
            $this->work->bytes(\strlen($origin->authoredExpression() ?? ''), 3);
        }
    }

    /** A single '*' emits six regex bytes. Include anchors, prefixes and capture names. */
    public function compilation(int $length, int $repetitions): void
    {
        $this->work->compilation($length, $repetitions);
    }

    public function evaluation(LayerDefinition $layer, int $names): void
    {
        // Row, explanation membership, separate outcomes, exhaustive alternatives.
        // The row also scans open questions, matches and established matches.
        $this->work->reserve(4, $names);
        $this->work->reserve(3, $names);
        $this->criteria($layer->membership, 1 + $names * 4);
        $exposures = $layer->exposes() ?? [];
        // Retained expressions and both projections, then first hit and every exposure.
        $this->work->reserve(\count($exposures), 3 + $names * 2);
        foreach ($exposures as $pattern) {
            $this->work->bytes(\strlen($pattern->rawPattern));
            $this->work->bytes(\strlen($pattern->regex));
            $this->work->bytes(\strlen($pattern->literalSubtreePrefix() ?? $pattern->exactName ?? ''));
        }
    }

    /** @param list<LayerDefinition> $layers */
    public function shadows(array $layers, int $names): void
    {
        if (\count($layers) < 2) {
            return;
        }
        $pairs = \count($layers) - 1;
        $this->work->reserve($pairs, $names);
        $this->work->reserve($pairs * $names, 5);
        $longest = 0;
        foreach ($layers as $layer) {
            $this->work->reserve(\count($layer->patterns()));
            foreach ($layer->patterns() as $pattern) {
                $longest = max($longest, \strlen($pattern));
            }
        }
        // The first established pattern may be inspected again for every later match.
        $this->work->bytes($longest, $pairs * $names, 6);
    }
}
