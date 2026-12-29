<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics;

use InvalidArgumentException;

final readonly class RankCriteria
{
    private function __construct(
        public string $key,
        public string $level,
        public int|float|null $minimum,
        public ?string $mode,
        public ?string $view,
    ) {}

    /** @param array<string,mixed> $input */
    public static function read(array $input): self
    {
        $key = self::option($input, 'key');
        $level = self::option($input, 'level');
        if ($key === null || !\in_array($level, ['class', 'method', 'function', 'file', 'namespace', 'project'], true)) {
            throw new InvalidArgumentException('Expected an exact metric key and --level=class|method|function|file|namespace|project.');
        }
        $consumers = self::option($input, 'consumers');
        $marked = self::option($input, 'marked');
        if ($consumers !== null && $marked !== null) {
            throw new InvalidArgumentException('Choose only one of --consumers and --marked.');
        }
        $view = $consumers ?? $marked;
        if ($view !== null && $level !== 'class') {
            throw new InvalidArgumentException('Dependency questions require a class declaration metric.');
        }

        $mode = $view === null ? null : self::joinMode($consumers);

        return new self($key, $level, RecordedNumber::minimum(self::option($input, 'minimum')), $mode, $view);
    }

    private static function joinMode(?string $consumers): string
    {
        return $consumers === null ? 'marked' : 'consumers';
    }

    /** @param array<string,mixed> $input */
    private static function option(array $input, string $name): ?string
    {
        $value = $input[$name] ?? null;
        if ($value !== null && (!\is_string($value) || $value === '')) {
            throw new InvalidArgumentException('Metric options require non-empty strings.');
        }

        return $value;
    }
}
