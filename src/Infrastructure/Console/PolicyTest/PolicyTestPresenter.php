<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Reporting\Publication\PublishedUtf8;

/** @phpstan-import-type Failure from PolicyTestReport */
final readonly class PolicyTestPresenter
{
    private const int TEXT_LIMIT = 50;

    public function __construct(private PolicyTestReport $report) {}

    public function text(): string
    {
        $failures = $this->report->failures();
        $lines = [];
        foreach (\array_slice($failures, 0, self::TEXT_LIMIT) as $failure) {
            array_push($lines, ...self::describe($failure), ...['']);
        }
        if (\count($failures) > self::TEXT_LIMIT) {
            array_push($lines, \sprintf('... and %d more; use --format=json for all of them.', \count($failures) - self::TEXT_LIMIT), '');
        }
        foreach ($this->report->notices() as $notice) {
            $lines[] = 'Note: ' . $notice;
        }
        $failed = $this->report->failedExpectations();
        $lines[] = \sprintf(
            '%d case(s) of %d expectation(s) judged: %s.',
            $this->report->cases,
            $this->report->expectations,
            $failed === 0 ? 'the policy answers as expected' : \sprintf('%d expectation(s) not met', $failed),
        );

        return implode("\n", $lines) . "\n";
    }

    public function json(int $exitCode): string
    {
        return PublishedUtf8::encodeJsonObject([
            'meta' => ProductIdentity::meta(gmdate('c')),
            'judged' => ['expectations' => $this->report->expectations, 'cases' => $this->report->cases],
            'notices' => $this->report->notices(),
            'failures' => array_map(static fn(array $failure): array => [
                'file' => $failure['file'],
                'entry' => $failure['entry'],
                'with' => (object) $failure['with'],
                'classes' => $failure['classes'],
                'kinds' => $failure['kinds'],
                'view' => $failure['mismatch']->view,
                'expected' => $failure['mismatch']->expected,
                'actual' => $failure['mismatch']->actual,
                'layers' => (object) $failure['mismatch']->layers,
                'note' => $failure['mismatch']->note,
                'objections' => array_map(
                    static fn(string $message, array $kinds): array => ['kinds' => $kinds, 'message' => $message],
                    array_keys($failure['objections']),
                    $failure['objections'],
                ),
            ], $this->report->failures()),
            'exit_code' => $exitCode,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** @param list<string> $kinds */
    private static function kinds(array $kinds): ?string
    {
        return match (\count($kinds)) {
            0 => null,
            \count(DependencyType::cases()) => 'every kind',
            default => 'kind ' . implode(', ', $kinds),
        };
    }

    /**
     * @param Failure $failure
     *
     * @return list<string>
     */
    private static function describe(array $failure): array
    {
        $mismatch = $failure['mismatch'];
        $with = [];
        foreach ($failure['with'] as $name => $value) {
            $with[] = $name . '=' . $value;
        }
        $layers = [];
        foreach ($mismatch->layers as $class => $layer) {
            $layers[] = $class . ': ' . $layer;
        }
        $where = array_filter([
            $mismatch->view === null ? null : 'view ' . $mismatch->view,
            self::kinds($failure['kinds']),
        ], static fn(?string $part): bool => $part !== null);

        return array_values(array_filter([
            \sprintf('%s [%d]%s', $failure['file'], $failure['entry'], $with === [] ? '' : ' with ' . implode(', ', $with)),
            '  ' . implode(' -> ', $failure['classes']),
            '  ' . ($where === [] ? '' : implode(', ', $where) . ': ') . \sprintf('expected %s, got %s', $mismatch->expected, $mismatch->actual),
            $layers === [] ? null : '  layers: ' . implode('; ', $layers),
            ...array_map(
                static fn(string $message, array $kinds): string => '  ' . ($kinds === $failure['kinds'] ? '' : implode(', ', $kinds) . ': ') . $message,
                array_keys($failure['objections']),
                $failure['objections'],
            ),
            $mismatch->note === null ? null : '  ' . $mismatch->note,
        ], static fn(?string $line): bool => $line !== null));
    }
}
