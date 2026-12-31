<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanation;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanationStatus;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryRunFacts;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\EffectiveBoundary;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunContext;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @phpstan-type InertRow array{selector: string, channel: ?string, reason: \Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertEntryReason, detail: string}
 * @phpstan-type CeilingRow array{verdict: ?string, reason: ?string, mode: ?string, ceiling: ?\Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel, inert: ?InertRow}
 * @phpstan-type AnnotationRow array{rule: string, line: int, warning: int|float|null, error: int|float|null}
 * @phpstan-type BoundaryRow array{channel: string, level: string, occurrence: ?string, edge: ?array{target: string, type: ?string}, view: ?string, locations: list<string>, current: \Qualimetrix\Analysis\Policy\Baseline\Contract\CurrentMeasurement, baseline: ?CeilingRow, configuredThreshold: array{state: string, value?: int|float|null, channel?: string, level?: string}, annotation: ?AnnotationRow}
 * @phpstan-type Answer array{meta: array<string, mixed>, subject: string, status: string, complete: bool, scope: list<string>, projectScope: ?string, analyzedFiles: int, reasons: list<array{path: string, kind: string, message: string}>, boundaries: list<BoundaryRow>, unidentifiedEntries: list<InertRow>, decisions: list<ControlExplanation>, manual: string, incompleteReason: ?string}
 */
final readonly class ExplanationAnswer
{
    public function __construct(
        private string $subject,
        private BaselineRunContext $context,
        private ChannelDeclarationRegistryInterface $declarations,
    ) {}

    public function facts(): BoundaryRunFacts
    {
        return new BoundaryRunFacts(
            $this->context->findings(),
            $this->context->coverage,
            $this->context->result()->measured->repository,
            array_column($this->context->result()->ruleExecution->decisions ?? [], 'channel'),
        );
    }

    public function publish(?BoundaryExplanation $explanation, OutputInterface $output, string $format, AnswerDelivery $delivery, string $missing): void
    {
        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false && \ini_get('serialize_precision') !== '-1') {
            throw new RuntimeException('Cannot guarantee round-trip metric precision.');
        }
        try {
            $document = $this->document($explanation);
            if ($format === 'json') {
                $payload = AnswerDelivery::encode($document);
                $delivery->publish($output, $format, $payload . "\n");
            } else {
                $delivery->publish($output, $format, BaselineExplanationRenderer::render($document, $output, $missing));
            }
        } finally {
            if ($previous !== false) {
                ini_set('serialize_precision', $previous);
            }
        }
    }

    /** @return Answer */
    private function document(?BoundaryExplanation $explanation): array
    {
        $coverage = $this->context->coverage->analysis;
        $boundaries = [];
        $decisions = [];
        foreach ($explanation->boundaries ?? [] as $boundary) {
            $decision = $this->control($boundary, $this->status($explanation));
            if ($decision !== null) {
                $decisions[$decision->channel] = $decision;
            }
            $boundaries[] = $this->boundary($boundary, $decision);
        }
        ksort($decisions);
        usort($boundaries, static fn(array $a, array $b): int => strcmp($a['channel'], $b['channel']));

        return [
            'meta' => ProductIdentity::meta(gmdate('c')),
            'subject' => $this->subject,
            'status' => $this->status($explanation),
            'complete' => $coverage->isComplete(),
            'scope' => $this->context->scope->paths(),
            'projectScope' => $this->context->result()->measured->projectScope?->state()->value,
            'analyzedFiles' => $coverage->analyzedFilesCount(),
            'reasons' => $this->context->failureReasons,
            'boundaries' => $boundaries,
            'unidentifiedEntries' => array_map(self::inert(...), $explanation->unidentifiedEntries ?? []),
            'decisions' => array_values($decisions),
            'manual' => 'qmx man',
            'incompleteReason' => $this->context->incompleteReason,
        ];
    }

    private function status(?BoundaryExplanation $explanation): string
    {
        return match (true) {
            !$this->context->coverage->analysis->isComplete() => 'incomplete',
            $explanation === null, $this->context->coverage->analysis->isIntentionallyEmpty() => 'empty',
            $explanation->status === BoundaryExplanationStatus::BaselineOnly => 'baseline-only',
            default => 'current',
        };
    }

    private function control(EffectiveBoundary $boundary, string $status): ?ControlExplanation
    {
        $id = $boundary->identity;
        $decision = $this->context->result()->ruleExecution->decisions[$id->channel->code] ?? null;
        if ($decision === null || $decision->subject !== $id->subjectKey || $id->occurrenceKey !== null || $id->edge !== null) {
            return null;
        }

        return new ControlExplanation(
            $decision,
            $this->context,
            $status,
            $boundary->baseline?->comparison(),
            $boundary->baseline?->reason,
            $boundary->now->count,
        );
    }

    /** @return BoundaryRow */
    private function boundary(EffectiveBoundary $boundary, ?ControlExplanation $decision): array
    {
        $identity = $boundary->identity;
        $annotation = $boundary->annotation;
        $level = $boundary->level();
        $threshold = $this->threshold($boundary);

        return [
            'channel' => $identity->channel->code,
            'level' => $level->value,
            'occurrence' => $identity->occurrenceKey,
            'edge' => $identity->edge === null ? null : ['target' => $identity->edge->target, 'type' => $identity->edge->type?->value],
            'view' => $boundary->currentView,
            'locations' => $boundary->currentLocations,
            'current' => $boundary->now,
            'baseline' => self::baseline($boundary),
            'configuredThreshold' => $decision === null
                ? ['state' => $threshold, 'value' => $threshold === 'configured' ? $boundary->configuredThreshold : null]
                : ['state' => 'decision', 'channel' => $decision->channel, 'level' => $decision->level],
            'annotation' => $annotation === null ? null : [
                'rule' => $annotation->rulePattern,
                'line' => $annotation->line,
                'warning' => $annotation->warning,
                'error' => $annotation->error,
            ],
        ];
    }

    /** @return ?CeilingRow */
    private static function baseline(EffectiveBoundary $boundary): ?array
    {
        $source = $boundary->baseline;
        return $source === null ? null : [
            'verdict' => $source->comparison(),
            'reason' => $source->reason,
            'mode' => $source->inert === null ? ($source->mode->value ?? 'ceiling') : null,
            'ceiling' => $source->accepted,
            'inert' => $source->inert === null ? null : self::inert($source->inert),
        ];
    }

    private function threshold(EffectiveBoundary $boundary): string
    {
        $declaration = $this->declarations->declarationFor($boundary->identity->channel);
        return match (true) {
            $declaration === null => 'unresolved',
            !$declaration->usesProducerWarningBoundary, $declaration->direction === null, $boundary->now->subjectLevel !== null => 'not-applicable',
            $boundary->configuredThreshold === null => 'unresolved',
            default => 'configured',
        };
    }

    /** @return InertRow */
    private static function inert(InertBaselineEntry $entry): array
    {
        return ['selector' => $entry->selector->value, 'channel' => $entry->channelKey, 'reason' => $entry->reason, 'detail' => $entry->detail];
    }
}
