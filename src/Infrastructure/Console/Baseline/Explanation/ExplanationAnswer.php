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
                $payload = json_encode($document, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
                $delivery->publish($output, $format, $payload . "\n");
            } else {
                $delivery->publish($output, $format, BaselineExplanationRenderer::render($document, $output, $missing, $this->context));
            }
        } finally {
            if ($previous !== false) {
                ini_set('serialize_precision', $previous);
            }
        }
    }

    /** @return array<string, mixed> */
    private function document(?BoundaryExplanation $explanation): array
    {
        $coverage = $this->context->coverage->analysis;
        $reasons = [];
        foreach ($coverage->failures as $failure) {
            $reasons[] = ['path' => $failure->path->value(), 'kind' => $failure->kind->value, 'message' => $failure->message];
        }
        $boundaries = [];
        $decisions = [];
        foreach ($explanation->boundaries ?? [] as $boundary) {
            $decision = $this->control($boundary);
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
            'reasons' => $reasons,
            'boundaries' => $boundaries,
            'unidentifiedEntries' => array_map(self::inert(...), $explanation->unidentifiedEntries ?? []),
            'decisions' => array_values($decisions),
            'manual' => ProductIdentity::pointerText(),
        ];
    }

    private function status(?BoundaryExplanation $explanation): string
    {
        return match (true) {
            !$this->context->coverage->analysis->isComplete() => 'incomplete',
            $explanation === null => 'empty',
            $explanation->status === BoundaryExplanationStatus::BaselineOnly => 'baseline-only',
            default => 'current',
        };
    }

    private function control(EffectiveBoundary $boundary): ?ControlExplanation
    {
        $id = $boundary->identity;
        $decision = $this->context->result()->ruleExecution->decisions[$id->channel->code] ?? null;
        if ($decision === null || $decision->subject !== $id->subjectKey || $id->occurrenceKey !== null || $id->edge !== null) {
            return null;
        }

        return new ControlExplanation(
            $decision,
            $this->context,
            $boundary->level()->value,
            $boundary->baseline?->comparison(),
            $boundary->baseline?->reason,
            $boundary->now->count,
        );
    }

    /** @return array<string, mixed> */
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

    /** @return array<string, mixed>|null */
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

    /** @return array<string, mixed> */
    private static function inert(InertBaselineEntry $entry): array
    {
        return ['selector' => $entry->selector->value, 'channel' => $entry->channelKey, 'reason' => $entry->reason, 'detail' => $entry->detail];
    }
}
