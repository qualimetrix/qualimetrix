<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\SourceText\SourceBytes;

/** Render already bounded public facts. Preserve lists and protect terminal text. */
final readonly class QueryAnswer
{
    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $data
     */
    public function __construct(private array $fields, private array $data, public bool $complete) {}

    /** @param array<string,mixed> $arguments */
    public static function ask(SnapshotSelection $selection, string $operation, array $arguments, int $limit): self
    {
        $summary = $selection->summary;
        try {
            $answer = $selection->ask($operation, $arguments, $limit);
        } catch (ReachLimit $failure) {
            $advice = match (true) {
                $failure->dimension === 'work' => 'Increase --max-reach-work.',
                $summary['complete'] => 'The first result exceeds the preview. Inspect the graph with snapshot:export ' . $summary['id'] . ' --format=json.',
                default => 'The first result exceeds the preview. Full graph export requires complete collection.',
            };

            throw new InvalidArgumentException($failure->getMessage() . ' ' . $advice, previous: $failure);
        }
        $age = time() - $summary['created'];
        $fields = [
            'id' => $summary['id'],
            'ageSeconds' => max(0, $age),
            'clockRegression' => $age < 0,
            'status' => $summary['status'],
        ] + array_intersect_key($summary, ['reason' => true, 'warning' => true]);

        return new self($fields, $answer, $summary['complete']);
    }

    public function render(string $format): string
    {
        $fields = $this->fields + ['complete' => $this->complete];
        if ($format === 'json') {
            $document = ['meta' => ProductIdentity::meta(gmdate('c'))] + $fields + $this->data;

            return json_encode(self::safe($document), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n";
        }
        return $this->text($fields);
    }

    /** @param array<string,mixed> $fields */
    private function text(array $fields): string
    {
        $lines = [implode('  ', array_filter([
            $fields['id'] ?? null,
            ($fields['clockRegression'] ?? false) === true ? 'clock regression' : self::age($fields['ageSeconds'] ?? null),
            $fields['status'],
            $fields['reason'] ?? null,
        ], static fn(mixed $value): bool => $value !== null))];
        if (!$this->complete) {
            $lines[] = 'Incomplete analysis.';
        }
        if (isset($fields['warning'])) {
            $lines[] = $fields['warning'];
        }
        foreach (self::lines($this->data, '') as $line) {
            $lines[] = $line;
        }

        $lines[] = ProductIdentity::pointerText();

        return implode("\n", $lines) . "\n";
    }

    private static function age(?int $seconds): ?string
    {
        return $seconds === null ? null : $seconds . 's ago';
    }

    private static function safe(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return \is_string($value) ? SourceBytes::framed($value) : $value;
        }

        return array_map(self::safe(...), $value);
    }

    /**
     * @param array<mixed> $data
     *
     * @return iterable<string>
     */
    private static function lines(array $data, string $indent): iterable
    {
        foreach ($data as $name => $value) {
            if ($name === 'omitted' && ($value === 0 || $value === ['added' => 0, 'removed' => 0])) {
                continue;
            }
            $label = \is_int($name) ? '-' : $name . ':';
            if ($name === 'omitted') {
                $label = 'Truncated: omitted';
            }
            if (\is_array($value) && $value !== []) {
                yield $indent . $label;
                yield from self::lines($value, $indent . '  ');
                continue;
            }
            yield $indent . $label . ' ' . json_encode(self::safe($value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        }
    }
}
