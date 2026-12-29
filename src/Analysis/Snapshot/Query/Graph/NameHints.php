<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use InvalidArgumentException;

/** Keep only the best few spellings, including when every distance ties. */
final class NameHints
{
    private const int MAX_BYTES = 160;

    /** @var list<array{int,string}> */
    private array $best = [];

    public function __construct(private readonly int $limit) {}

    public function add(string $name, int $distance = 0): void
    {
        $this->best[] = [$distance, $name];
        usort($this->best, static fn(array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : $a[0] <=> $b[0]);
        // A one-item preview must still detect ambiguity.
        if (\count($this->best) > 3) {
            array_pop($this->best);
        }
    }

    public function unique(string $subject): ?string
    {
        if (\count($this->best) > 1) {
            $this->refuse('Ambiguous ' . $subject, 'Matches');
        }

        return $this->best[0][1] ?? null;
    }

    /** @param iterable<string> $candidates */
    public function unknown(string $subject, string $written, iterable $candidates): never
    {
        $short = $subject === 'class' && !str_contains($written, '\\');
        $lookup = $subject === 'class' ? ltrim($written, '\\') : $written;
        // Rank bounded text fragments for both class and view hints. Only
        // QuestionNames resolves an actual class identity or accepts a match.
        $needle = strtolower(substr($lookup, -self::MAX_BYTES));
        foreach ($candidates as $name) {
            $candidate = $short ? self::shortName($name) : $name;
            $distance = levenshtein($needle, strtolower(substr($candidate, -self::MAX_BYTES)));
            $this->add($name, $distance);
        }
        $this->refuse('Unknown ' . $subject . ' ' . self::display($lookup), 'Closest names');
    }

    public static function shortName(string $name): string
    {
        $separator = strrpos($name, '\\');

        return $separator === false ? $name : substr($name, $separator + 1);
    }

    private function refuse(string $reason, string $label): never
    {
        $names = [];
        foreach (\array_slice($this->best, 0, $this->limit) as [, $name]) {
            $names[] = self::display($name);
        }

        throw new InvalidArgumentException($reason . '.' . ($names === [] ? '' : ' ' . $label . ': ' . implode(', ', $names) . '.'));
    }

    private static function display(string $name): string
    {
        $bounded = \strlen($name) > self::MAX_BYTES ? '...' . substr($name, -self::MAX_BYTES) : $name;

        return str_replace('%5C', '\\', rawurlencode($bounded));
    }
}
