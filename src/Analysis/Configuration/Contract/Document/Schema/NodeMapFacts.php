<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Document\Schema;

use LogicException;

/** Fixed keys or named entries declared by one map. */
final readonly class NodeMapFacts
{
    /** @param array<string, string> $retiredKeys */
    public function __construct(
        public KeyDictionary $keys,
        public ?string $bareField = null,
        public array $retiredKeys = [],
        public ?NameVocabulary $names = null,
        public ?string $wholeEntry = null,
        public ?string $removalNotice = null,
    ) {}

    public function assertRemovalAllowed(MergePolicy $policy, ?string $notice): void
    {
        if ($notice !== null && ($policy !== MergePolicy::DeepMerge || $this->bareField !== null || trim($notice) === '')) {
            throw new LogicException('Removal requires named records without a boolean shorthand and a nonempty notice.');
        }
    }

    public function withBareField(string $field): self
    {
        return new self($this->keys, $field, $this->retiredKeys, $this->names, $this->wholeEntry, $this->removalNotice);
    }

    /** @param array<string, string> $retiredKeys */
    public function withRetiredKeys(array $retiredKeys): self
    {
        foreach ($retiredKeys as $key => $sentence) {
            KeyDictionary::assertCanonical($key);
            if (\in_array($key, $this->keys->keys(), true)) {
                throw new LogicException(\sprintf('Retired key "%s" is still declared.', $key));
            }
            if ($sentence === '') {
                throw new LogicException('A retired key needs replacement wording.');
            }
        }
        return new self($this->keys, $this->bareField, $retiredKeys, $this->names, $this->wholeEntry, $this->removalNotice);
    }

    public function describe(): string
    {
        return $this->bareField === null ? 'a map' : \sprintf('a map or a boolean for "%s"', $this->bareField);
    }
}
