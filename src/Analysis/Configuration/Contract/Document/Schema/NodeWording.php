<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Document\Schema;

use LogicException;

/**
 * What the engine tells an author about one node beyond the form of its
 * value: the likely intent it adds when it refuses a value written there, and
 * the warning it raises when a written empty list replaces a non-empty one.
 * The description is documentation for editors; the engine never reads it.
 */
final readonly class NodeWording
{
    /** @param list<LiteralHint> $literalHints */
    public function __construct(
        public ?string $hint = null,
        public ?string $emptyOverrideNotice = null,
        public array $literalHints = [],
        public ?string $description = null,
    ) {
        $literals = [];
        foreach ($literalHints as $literalHint) {
            if (\in_array($literalHint->literal, $literals, true)) {
                throw new LogicException(\sprintf('Two hints are declared for the literal %s.', var_export($literalHint->literal, true)));
            }
            $literals[] = $literalHint->literal;
        }
    }

    /**
     * This wording with the sentences given replaced; one not given stays.
     *
     * @param ?list<LiteralHint> $literalHints
     */
    public function with(?string $hint = null, ?string $emptyOverrideNotice = null, ?array $literalHints = null, ?string $description = null): self
    {
        return new self(
            $hint ?? $this->hint,
            $emptyOverrideNotice ?? $this->emptyOverrideNotice,
            $literalHints ?? $this->literalHints,
            $description ?? $this->description,
        );
    }

    /** A hint for a word the vocabulary accepts would never be read. */
    public function assertEveryLiteralHintCanFire(?SchemaWordSet $words): void
    {
        foreach ($this->literalHints as $literalHint) {
            if (\is_string($literalHint->literal) && $words?->contains($literalHint->literal) === true) {
                throw new LogicException(\sprintf('A hint for "%s" can never be given: the node accepts that word.', $literalHint->literal));
            }
        }
    }

    /**
     * The advice for a refused value: the hint declared for exactly that
     * scalar, otherwise the general hint.
     *
     * @qmx-ignore code-smell.boolean-argument -- The boolean is the refused scalar a hint may be declared for, not a behavior switch.
     *
     * @param int|float|string|bool|null $written the refused scalar; null when what was written is not a scalar
     */
    public function adviceFor(int|float|string|bool|null $written): ?string
    {
        foreach ($this->literalHints as $literalHint) {
            if ($literalHint->literal === $written) {
                return $literalHint->sentence;
            }
        }

        return $this->hint;
    }
}
