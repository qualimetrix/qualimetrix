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
    ) {}

    public function withBareField(string $field): self
    {
        return new self($this->keys, $field, $this->retiredKeys, $this->names, $this->wholeEntry);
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
        return new self($this->keys, $this->bareField, $retiredKeys, $this->names, $this->wholeEntry);
    }

    public function describe(): string
    {
        return $this->bareField === null ? 'a map' : \sprintf('a map or a boolean for "%s"', $this->bareField);
    }
}
