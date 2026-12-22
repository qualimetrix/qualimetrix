<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Resolved;

use HashContext;
use UnexpectedValueException;

/** @internal One allowance for the resolved traversal and every raw value it emits. */
final class FingerprintStream
{
    private readonly HashContext $hash;

    public function __construct(private int $entries, private int $bytes)
    {
        $this->hash = hash_init('sha256');
    }

    public function finish(): string
    {
        return hash_final($this->hash);
    }

    public function entry(): void
    {
        if ($this->entries < 1) {
            throw new UnexpectedValueException();
        }
        --$this->entries;
    }

    public function shape(string $tag): void
    {
        hash_update($this->hash, $tag);
    }

    public function beginArray(int $count, int $depth = 0): void
    {
        if ($depth >= 512) {
            throw new UnexpectedValueException();
        }
        hash_update($this->hash, 'a' . $count . ':');
    }

    /** Fixed fields and keys belong to the enclosing entry. */
    public function scalar(mixed $value): void
    {
        match (true) {
            $value === null => hash_update($this->hash, 'n'),
            \is_bool($value) => hash_update($this->hash, $value ? 't' : 'f'),
            \is_int($value) => hash_update($this->hash, 'i' . $value . ';'),
            \is_float($value) => hash_update($this->hash, 'd' . pack('E', $value)),
            \is_string($value) => $this->text($value),
            default => throw new UnexpectedValueException(),
        };
    }

    public function raw(mixed $value, int $depth = 0, int|string|null $key = null): void
    {
        $this->entry();
        if ($key !== null) {
            $this->scalar($key);
        }
        if (!\is_array($value)) {
            $this->scalar($value);
            return;
        }

        $this->beginArray(\count($value), $depth);
        foreach ($value as $key => $child) {
            $this->raw($child, $depth + 1, $key);
        }
    }

    private function text(string $value): void
    {
        $length = \strlen($value);
        if ($length > $this->bytes) {
            throw new UnexpectedValueException();
        }
        $this->bytes -= $length;
        hash_update($this->hash, 's' . $length . ':');
        hash_update($this->hash, $value);
    }
}
