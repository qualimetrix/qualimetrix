<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanation;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanationStatus;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\EffectiveBoundary;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunContext;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class ExplanationAnswer
{
    public function __construct(
        private string $subject,
        private BaselineRunContext $context,
        private ChannelDeclarationRegistryInterface $declarations,
    ) {}

    public function publish(?BoundaryExplanation $explanation, OutputInterface $output, string $format, InvocationChannels $channels, bool $hasBaseline): void
    {
        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false && \ini_get('serialize_precision') !== '-1') {
            throw new RuntimeException('Cannot guarantee round-trip metric precision.');
        }
        try {
            if ($format === 'json') {
                $payload = json_encode($this->document($explanation), \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
                OutputHelper::writeJson($output, $payload . "\n", $channels);
            } else {
                BaselineExplanationRenderer::render($explanation, $output, $hasBaseline, $this->context);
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
        $status = match (true) {
            !$coverage->isComplete() => 'incomplete',
            $explanation === null => 'empty',
            $explanation->status === BoundaryExplanationStatus::BaselineOnly => 'baseline-only',
            default => 'current',
        };
        $reasons = [];
        foreach ($coverage->failures as $failure) {
            $reasons[] = ['path' => $failure->path->value(), 'kind' => $failure->kind->value, 'message' => $failure->message];
        }
        $boundaries = array_map($this->boundary(...), $explanation->boundaries ?? []);
        usort($boundaries, static fn(array $a, array $b): int => strcmp($a['channel'], $b['channel']));

        return [
            'subject' => $this->subject,
            'status' => $status,
            'complete' => $coverage->isComplete(),
            'scope' => $this->context->scope->paths(),
            'analyzedFiles' => $coverage->analyzedFilesCount(),
            'reasons' => $reasons,
            'boundaries' => $boundaries,
            'unidentifiedEntries' => array_map(self::inert(...), $explanation->unidentifiedEntries ?? []),
            'decisions' => [],
            'manual' => ProductIdentity::pointerText(),
        ];
    }

    /** @return array<string, mixed> */
    private function boundary(EffectiveBoundary $boundary): array
    {
        $identity = $boundary->identity;
        $source = $boundary->baseline;
        $annotation = $boundary->annotation;
        $declaration = $this->declarations->declarationFor($identity->channel);
        $level = MetricSubject::levelOfCanonical($identity->subjectKey);
        $threshold = match (true) {
            $declaration === null => 'unresolved',
            !$declaration->usesProducerWarningBoundary, $declaration->direction === null, !\in_array($level, $declaration->levels, true) => 'not-applicable',
            $boundary->configuredThreshold === null => 'unresolved',
            default => 'configured',
        };

        return [
            'channel' => $identity->channel->code,
            'level' => $level->value,
            'occurrence' => $identity->occurrenceKey,
            'edge' => $identity->edge === null ? null : ['target' => $identity->edge->target, 'type' => $identity->edge->type?->value],
            'view' => $boundary->currentView,
            'locations' => $boundary->currentLocations,
            'current' => $boundary->now,
            'baseline' => $source === null ? null : [
                'verdict' => $source->verdict,
                'reason' => $source->reason,
                'mode' => $source->inert === null ? ($source->mode->value ?? 'ceiling') : null,
                'ceiling' => $source->accepted,
                'inert' => $source->inert === null ? null : self::inert($source->inert),
            ],
            'configuredThreshold' => ['state' => $threshold, 'value' => $threshold === 'configured' ? $boundary->configuredThreshold : null],
            'annotation' => $annotation === null ? null : [
                'rule' => $annotation->rulePattern,
                'line' => $annotation->line,
                'warning' => $annotation->warning,
                'error' => $annotation->error,
            ],
        ];
    }

    /** @return array<string, string|null> */
    private static function inert(InertBaselineEntry $entry): array
    {
        return ['selector' => $entry->selector->value, 'channel' => $entry->channelKey, 'reason' => $entry->reason->value, 'detail' => $entry->detail];
    }
}
