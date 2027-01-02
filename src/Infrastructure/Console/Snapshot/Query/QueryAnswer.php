<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Closure;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\ReachQuestion;

/** Render already bounded public facts: the snapshot status, then the question's own lines or JSON fields. */
final readonly class QueryAnswer
{
    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $data
     * @param (Closure(array<string,mixed>):iterable<string>)|string $lines A line provider or a batch already rendered in the requested format.
     * @param (Closure(mixed):string)|null $encode
     */
    public function __construct(private array $fields, private array $data, public bool $complete, private Closure|string $lines, private ?Closure $encode = null) {}

    /** @param array{complete:bool, ...} $summary */
    public static function rendered(string $content, array $summary): self
    {
        return new self([], [], $summary['complete'], $content);
    }

    /**
     * @param Closure():array<string,mixed> $question
     * @param array<string,mixed> $summary
     * @param Closure(array<string,mixed>):iterable<string> $lines
     */
    public static function to(Closure $question, array $summary, Closure $lines): self
    {
        $answer = ReachQuestion::ask($question, $summary);

        return self::single($summary, $answer, $lines);
    }

    /**
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $answer
     * @param Closure(array<string,mixed>):iterable<string> $lines
     * @param (Closure(mixed):string)|null $encode
     */
    private static function single(array $summary, array $answer, Closure $lines, ?Closure $encode = null): self
    {
        $age = time() - $summary['created'];
        $fields = [
            'id' => $summary['id'],
            'ageSeconds' => max(0, $age),
            'clockRegression' => $age < 0,
            'status' => $summary['status'],
        ] + array_intersect_key($summary, ['reason' => true, 'warning' => true]);

        return new self($fields, $answer, $summary['complete'], $lines, $encode);
    }

    /** @param array<string,mixed> $answer */
    public static function metrics(array $answer): self
    {
        $summary = array_intersect_key($answer, array_flip(['id', 'status', 'complete', 'created']));
        $data = $answer;
        unset($data['id'], $data['status'], $data['complete']);

        return self::single($summary, $data, MetricOutput::lines(...), MetricOutput::encode(...));
    }

    /** @param array<string,mixed> $answer */
    public static function comparing(array $answer): self
    {
        $complete = $answer['before']['complete'] === true && $answer['after']['complete'] === true;

        return new self(['status' => 'fixed snapshots'], $answer, $complete, DiffText::answer(...));
    }

    public function render(string $format): string
    {
        if (\is_string($this->lines)) {
            return $this->lines;
        }
        $fields = $this->fields + ['complete' => $this->complete];
        if ($format === 'json') {
            $document = ['meta' => ProductIdentity::meta(gmdate('c'))] + $fields + $this->data;

            $framed = PlainText::framed($document);

            return ($this->encode === null ? json_encode($framed, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) : ($this->encode)($framed)) . "\n";
        }
        return $this->text($fields, ($this->lines)($this->data));
    }

    /**
     * @param array<string,mixed> $fields
     * @param iterable<string> $answer
     */
    private function text(array $fields, iterable $answer): string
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
        foreach ($answer as $line) {
            $lines[] = $line;
        }

        $lines[] = ProductIdentity::pointerText();

        return implode("\n", $lines) . "\n";
    }

    private static function age(?int $seconds): ?string
    {
        return $seconds === null ? null : $seconds . 's ago';
    }
}
