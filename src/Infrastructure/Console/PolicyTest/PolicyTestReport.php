<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Mismatch;

/**
 * Failures of one test run, with the kinds that gave one answer in one record.
 *
 * @phpstan-type Failure array{file: string, entry: int, with: array<string, string>, classes: non-empty-list<string>, kinds: list<string>, mismatch: Mismatch}
 */
final class PolicyTestReport
{
    public private(set) int $expectations = 0;
    public private(set) int $cases = 0;

    /** @var array<string, true> */
    private array $failedEntries = [];

    /** @var array<string, true> */
    private array $notices;

    /** @var array<string, Failure> */
    private array $failures = [];

    /** @param list<string> $notices */
    public function __construct(array $notices)
    {
        $this->notices = array_fill_keys($notices, true);
    }

    public function beginEntry(): void
    {
        ++$this->expectations;
    }

    /**
     * @param list<Mismatch> $mismatches
     * @param array<string, array<string, LayerAnswer>> $layers
     */
    public function record(string $file, ExpectationCase $case, array $mismatches, array $layers): void
    {
        ++$this->cases;
        foreach ($layers as $answers) {
            foreach (array_filter($answers, static fn(LayerAnswer $answer): bool => $answer->ignoresUnknownAttributes()) as $class => $_) {
                $this->notices[\sprintf('Attributes of %s are unknown here, as they are to "check".', $class)] = true;
            }
        }
        foreach ($mismatches as $mismatch) {
            $this->failedEntries[$file . "\0" . $case->entry] = true;
            $key = serialize([$file, $case->entry, $case->bindings, self::withoutKind($mismatch, $case)]);
            $this->failures[$key] ??= [
                'file' => $file,
                'entry' => $case->entry,
                'with' => $case->bindings,
                'classes' => $case->classes,
                'kinds' => [],
                'mismatch' => $mismatch,
            ];
            if ($case->kind !== null) {
                $this->failures[$key]['kinds'][] = $case->kind;
            }
        }
    }

    /** @return list<Failure> */
    public function failures(): array
    {
        return array_values($this->failures);
    }

    public function failedExpectations(): int
    {
        return \count($this->failedEntries);
    }

    /** @return list<string> */
    public function notices(): array
    {
        return array_keys($this->notices);
    }

    /** @return list<mixed> */
    private static function withoutKind(Mismatch $mismatch, ExpectationCase $case): array
    {
        $kind = '-' . $case->kind . '->';

        return [$mismatch->view, str_replace($kind, '->', $mismatch->expected), $mismatch->actual, $mismatch->layers, $mismatch->note];
    }
}
