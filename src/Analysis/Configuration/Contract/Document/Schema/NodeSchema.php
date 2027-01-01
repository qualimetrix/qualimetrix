<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Document\Schema;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Configuration\ConfigKeySpelling;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;

/**
 * What one node of the configuration document may hold and how the layers
 * that wrote it combine.
 *
 * Map keys are declared in one canonical spelling — lowercase words joined by
 * `_` or `-` — and an author may write any of the three spellings
 * {@see ConfigKeySpelling::acceptedSpellings()} gives; any other spelling of
 * the same words is refused with the canonical one offered.
 *
 * An empty collection reads by the node's declaration, because a format may
 * not tell `{}` from `[]` (YAML parsed into PHP does not): on a map it is a
 * written empty map and changes nothing, on a replaced list it is an empty
 * list that replaces, on an accumulated set it adds nothing.
 */
final readonly class NodeSchema
{
    public NodeScalarFacts $scalar;
    public NodeMapFacts $map;
    public ?NodeCollectionFacts $collection;
    public ?self $element;
    public ?self $entry;
    /** @var ?Closure(string): ?self */
    public ?Closure $namedEntrySchema;

    /**
     * @param (Closure(ResolvedValueInterface, list<string>): void)|IntegerJudgement|null $layerJudge
     * @param array<string, self> $fields
     * @param self|(Closure(string): ?self)|null $member List element or named entry
     */
    private function __construct(
        public MergePolicy $policy,
        private NodeScalarFacts|NodeMapFacts|NodeCollectionFacts $facts,
        public NodeWording $wording = new NodeWording(),
        public Closure|IntegerJudgement|null $layerJudge = null,
        public array $fields = [],
        private self|Closure|null $member = null,
        public ?string $unwrittenRefusal = null,
    ) {
        $this->scalar = $facts instanceof NodeScalarFacts ? $facts : new NodeScalarFacts();
        $this->map = $facts instanceof NodeMapFacts ? $facts : new NodeMapFacts(KeyDictionary::none());
        $this->collection = $facts instanceof NodeCollectionFacts ? $facts : null;
        $fixed = $member instanceof self ? $member : null;
        [$this->element, $this->entry] = $this->collection === null ? [null, $fixed] : [$fixed, null];
        $this->namedEntrySchema = $member instanceof Closure ? $member : null;
    }

    public static function scalar(ScalarForm ...$forms): self
    {
        return new self(MergePolicy::LastWriterWins, new NodeScalarFacts(array_values($forms)));
    }

    /** @param array<string, self> $fields canonical key => schema */
    public static function map(array $fields, Shorthand ...$shorthands): self
    {
        $children = array_map(static fn(self $field): ?KeyDictionary => $field->policy === MergePolicy::DeepMerge ? $field->map->keys : null, $fields);
        $keys = KeyDictionary::of($children, array_values($shorthands));

        return new self(MergePolicy::DeepMerge, new NodeMapFacts($keys), fields: $fields);
    }

    public static function list(self $element): self
    {
        return new self(MergePolicy::Replace, new NodeCollectionFacts(), member: $element);
    }

    public static function set(self $element): self
    {
        return new self(MergePolicy::Accumulate, new NodeCollectionFacts(), member: $element);
    }

    /**
     * @param ?string $wholeEntry the entry a bare scalar stands for: written in place of the map, it states
     *                            the map whole, and the entries of the layers below do not survive it.
     *                            A written map still merges with them entry by entry.
     */
    public static function namedMap(self $entry, ?NameVocabulary $names = null, ?string $wholeEntry = null, ?string $removalNotice = null): self
    {
        if ($wholeEntry !== null && $entry->policy !== MergePolicy::LastWriterWins) {
            throw new LogicException('Only a map of named scalars can be stated whole by one of its entries.');
        }

        $entry->map->assertRemovalAllowed($entry->policy, $removalNotice);

        return new self(MergePolicy::ByName, new NodeMapFacts(KeyDictionary::none(), names: $names, wholeEntry: $wholeEntry, removalNotice: $removalNotice), member: $entry);
    }

    /** @param Closure(string): ?self $entryForName */
    public static function namedMapOf(Closure $entryForName, NameVocabulary $names): self
    {
        return new self(MergePolicy::ByName, new NodeMapFacts(KeyDictionary::none(), names: $names), member: $entryForName);
    }

    public function entryForName(string $name): ?self
    {
        return $this->namedEntrySchema === null ? $this->entry : ($this->namedEntrySchema)($name);
    }

    public static function opaque(): self
    {
        return new self(MergePolicy::PerLayer, new NodeScalarFacts());
    }

    /**
     * Replaces the sentences given; one not given stays. An empty-override notice is for a replaced list only.
     *
     * @param ?list<LiteralHint> $literalHints Advice for exact refused scalars, in place of the general hint.
     * @param ?string $unwrittenRefusal Refuse this field if explicitly written without a value in any layer.
     */
    public function withWording(?string $hint = null, ?array $literalHints = null, ?string $emptyOverrideNotice = null, ?string $description = null, ?string $unwrittenRefusal = null): self
    {
        if ($emptyOverrideNotice !== null && $this->policy !== MergePolicy::Replace) {
            throw new LogicException('Only a replaced list can announce an empty override.');
        }
        $wording = $this->wording->with($hint, $emptyOverrideNotice, $literalHints, $description);
        $wording->assertEveryLiteralHintCanFire($this->scalar->words);

        return $this->recompose(wording: $wording, unwrittenRefusal: $unwrittenRefusal);
    }

    /** @param (Closure(ResolvedValueInterface, list<string>): void)|IntegerJudgement $judge */
    public function judgedInEachLayer(Closure|IntegerJudgement $judge): self
    {
        if ($judge instanceof IntegerJudgement && ($this->policy !== MergePolicy::LastWriterWins || $this->scalar->forms !== [ScalarForm::Integer])) {
            throw new LogicException('An integer judgement requires a last-writer-wins integer scalar.');
        }
        return $this->recompose(layerJudge: $judge);
    }

    public function bareFor(string $field): self
    {
        $target = $this->fields[$field] ?? null;
        if ($this->policy !== MergePolicy::DeepMerge || $target?->scalar->forms !== [ScalarForm::Boolean]) {
            throw new LogicException('A bare map value requires a declared boolean field.');
        }
        return $this->recompose($this->map->withBareField($field));
    }

    public function admittingBareElement(): self
    {
        if ($this->policy !== MergePolicy::Replace && $this->policy !== MergePolicy::Accumulate) {
            throw new LogicException('Only a list can admit a bare element.');
        }
        if ($this->element === null) {
            throw new LogicException('A list needs an element schema.');
        }
        return $this->recompose(new NodeCollectionFacts(BareElementPolicy::SingleAllowed));
    }

    /** @param array<string, string> $sentenceByRetiredKey */
    public function retiring(array $sentenceByRetiredKey): self
    {
        if ($this->policy !== MergePolicy::DeepMerge) {
            throw new LogicException('Only a map can retire keys.');
        }
        return $this->recompose($this->map->withRetiredKeys($sentenceByRetiredKey));
    }

    public function atLeast(int|float $minimum): self
    {
        if ($this->policy !== MergePolicy::LastWriterWins) {
            throw new LogicException('A numeric floor requires a numeric scalar.');
        }
        return $this->recompose($this->scalar->atLeast($minimum));
    }

    public function words(SchemaWordSet $words): self
    {
        if ($this->policy !== MergePolicy::LastWriterWins) {
            throw new LogicException('A word vocabulary requires a string scalar and at least one word.');
        }
        $scalar = $this->scalar->words($words);
        $this->wording->assertEveryLiteralHintCanFire($scalar->words);

        return $this->recompose($scalar);
    }

    public function nonEmpty(): self
    {
        if ($this->policy !== MergePolicy::LastWriterWins) {
            throw new LogicException('Non-empty text requires a string scalar.');
        }
        return $this->recompose($this->scalar->nonEmpty());
    }

    public function describe(): string
    {
        return $this->policy->specialDescription() ?? $this->facts->describe();
    }

    /** @param (Closure(ResolvedValueInterface, list<string>): void)|IntegerJudgement|null $layerJudge */
    private function recompose(
        NodeScalarFacts|NodeMapFacts|NodeCollectionFacts|null $facts = null,
        ?NodeWording $wording = null,
        Closure|IntegerJudgement|null $layerJudge = null,
        ?string $unwrittenRefusal = null,
    ): self {
        return new self(
            $this->policy,
            $facts ?? $this->facts,
            $wording ?? $this->wording,
            $layerJudge ?? $this->layerJudge,
            $this->fields,
            $this->member,
            $unwrittenRefusal ?? $this->unwrittenRefusal,
        );
    }
}
