<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use InvalidArgumentException;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;

/** Git object identity over the exact bytes passed to the parser. */
final readonly class BlobVersion implements SourceVersionInterface
{
    public function __construct(private string $id)
    {
        if (preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/', $id) !== 1 || trim($id, '0') === '') {
            throw new InvalidArgumentException('Expected a complete Git blob ID.');
        }
    }

    public function key(): string
    {
        return $this->id;
    }

    public function matches(string $bytes): bool
    {
        $context = hash_init(\strlen($this->id) === 40 ? 'sha1' : 'sha256');
        hash_update($context, 'blob ' . \strlen($bytes) . "\0");
        hash_update($context, $bytes);

        return hash_final($context) === $this->id;
    }
}
