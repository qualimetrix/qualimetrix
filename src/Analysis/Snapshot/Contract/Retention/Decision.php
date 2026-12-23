<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention;

use InvalidArgumentException;

final readonly class Decision
{
    /**
     * @param list<array{string, int}> $removals
     * @param list<string> $directories
     */
    private function __construct(
        public ?Refusal $refusal,
        public array $removals,
        public array $directories,
    ) {}

    public static function refused(Refusal $reason): self
    {
        return new self($reason, [], []);
    }

    /**
     * @param list<array{string, int}> $removals
     * @param list<string> $directories
     */
    public static function accepted(array $removals, array $directories): self
    {
        if (!array_is_list($removals) || !array_is_list($directories)) {
            throw new InvalidArgumentException('Expected ordered snapshot removal lists.');
        }

        // Rebuild both levels: a readonly array can retain references to rows or fields.
        $files = [];
        foreach ($removals as $pair) {
            $files[] = self::removal($pair);
        }
        $keys = [];
        foreach ($directories as $directory) {
            $keys[] = self::projectKey($directory);
        }

        return new self(null, $files, $keys);
    }

    /** @return array{string, int} */
    private static function removal(mixed $pair): array
    {
        if (!\is_array($pair) || !array_is_list($pair) || \count($pair) !== 2) {
            throw new InvalidArgumentException('Expected a project and publication order.');
        }
        [$key, $order] = $pair;
        if (!\is_int($order) || $order < 1) {
            throw new InvalidArgumentException('Expected a positive snapshot publication order.');
        }

        return [self::projectKey($key), $order];
    }

    private static function projectKey(mixed $key): string
    {
        if (!\is_string($key) || $key === '') {
            throw new InvalidArgumentException('Expected a nonempty snapshot project key.');
        }

        return $key;
    }
}
