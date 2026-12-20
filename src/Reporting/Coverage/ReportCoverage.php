<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Coverage;

use Qualimetrix\Core\SourceText\SourceBytes;

/** Explicit, analysis-layer-independent coverage projection for all formatters. */
final readonly class ReportCoverage
{
    public bool $executionComplete;

    /** @var array{status: string, reasons: array<string, int>, samples: list<string>, context: string}|null */
    private ?array $movementComparison;

    /**
     * @param list<CoverageFailure> $failures
     * @param array{executionComplete: bool, status: string, reasons: array<string, int>, samples: list<string>}|null $movement
     */
    public function __construct(
        public int $discovered,
        public int $analyzed,
        public int $generatedExcluded,
        public int $failed,
        public array $failures = [],
        public int $excluded = 0,
        ?array $movement = null,
    ) {
        $this->executionComplete = $movement['executionComplete'] ?? $this->isComplete();
        $this->movementComparison = $movement === null ? null : [
            'status' => $movement['status'],
            'reasons' => $movement['reasons'],
            'samples' => array_map(self::sample(...), $movement['samples']),
            'context' => 'selected PHP delta in the analysed working context',
        ];
    }

    private static function sample(string $path): string
    {
        return preg_replace_callback(
            '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{FFFE}\x{FFFF}]/u',
            static fn(array $match): string => rawurlencode($match[0]),
            SourceBytes::escape($path),
        ) ?? rawurlencode($path);
    }

    public function movementNote(): ?string
    {
        $movement = $this->movementComparison;
        if ($movement === null) {
            return null;
        }

        $note = \sprintf('Git movement comparison %s: %s.', $movement['status'], $movement['context']);
        $counts = [];
        foreach ($movement['reasons'] as $reason => $count) {
            $counts[] = \sprintf('%s: %d', $reason, $count);
        }
        if ($counts !== []) {
            $note .= ' Reasons: ' . implode(', ', $counts) . '. Absence of movement is unproven.';
        }
        if ($movement['samples'] !== []) {
            $note .= ' Examples: ' . implode(', ', $movement['samples']);
        }
        return $note;
    }

    public function incompleteMovementNote(): ?string
    {
        return $this->movementComparison === null || $this->movementComparison['status'] === 'complete' ? null : $this->movementNote();
    }

    /** @return array{movementComparison?: array<string, mixed>} */
    public function movementFields(): array
    {
        $movement = $this->movementComparison;
        if ($movement === null) {
            return [];
        }
        $movement['reasons'] = (object) $movement['reasons'];
        return ['movementComparison' => $movement];
    }

    public function isComplete(): bool
    {
        return $this->failed === 0;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'complete' => $this->isComplete(),
            'discovered' => $this->discovered,
            'analyzed' => $this->analyzed,
            'generatedExcluded' => $this->generatedExcluded,
            'failed' => $this->failed,
            'excluded' => $this->excluded,
            'failures' => array_map(
                static fn(CoverageFailure $failure): array => [
                    'path' => $failure->path,
                    'kind' => $failure->kind,
                    'message' => $failure->message,
                ],
                $this->failures,
            ),
        ];
    }
}
