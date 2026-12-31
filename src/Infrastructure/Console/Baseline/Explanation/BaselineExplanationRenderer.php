<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Baseline\Contract\CurrentMeasurement;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntryMode;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanation;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanationStatus;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\EffectiveBoundary;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\EffectiveBoundaryBaselineSource;
use Qualimetrix\Analysis\Run\Contract\Coverage\IncompleteAnalysisException;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunContext;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * How `baseline:explain` spells a {@see BoundaryExplanation} on the console —
 * the command decides what to explain, this class only how it reads.
 */
final class BaselineExplanationRenderer
{
    private const array VERDICTS = [
        'accepted' => ' (within accepted level)',
        'worsened' => ' (worsened)',
        'stale' => ' (stale)',
        'not-compared' => ' (not compared)',
        'outside-coverage' => ' (outside coverage)',
        'unmeasured' => ' (unmeasured)',
    ];

    private function __construct() {}

    public static function render(?BoundaryExplanation $explanation, OutputInterface $output, bool $hasBaseline, BaselineRunContext $context): void
    {
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $output->isDecorated(), $output->getFormatter());
        $coverage = $context->coverage->analysis;
        if (!$coverage->isComplete()) {
            $buffer->writeln((new IncompleteAnalysisException($coverage))->getMessage());
            foreach ($coverage->failures as $failure) {
                $buffer->writeln($failure->path->value() . ': ' . $failure->message, OutputInterface::OUTPUT_RAW);
            }
        }
        if ($explanation === null) {
            $buffer->writeln('Empty selection.');
        }
        if ($explanation !== null) {
            self::writeExplanation($explanation, $buffer, $hasBaseline ? 'not in the baseline' : '(none)', $context);
        }
        $buffer->writeln(\sprintf('<comment>%s</comment>', ProductIdentity::pointerText()));
        OutputHelper::write($output, $buffer->fetch());
    }

    private static function writeExplanation(BoundaryExplanation $explanation, OutputInterface $output, string $missing, BaselineRunContext $context): void
    {
        $complete = $context->coverage->analysis->isComplete();
        $output->writeln(\sprintf('Subject: <info>%s</info>', $explanation->subjectKey));
        if (($context->result()->ruleExecution->decisions ?? []) !== [] || !$complete) {
            $output->writeln('Scope: ' . implode(', ', $context->scope->paths()) . ' (' . ($context->result()->measured->projectScope?->state()->value ?? 'unknown') . ')', OutputInterface::OUTPUT_RAW);
        }

        if ($complete && $explanation->status === BoundaryExplanationStatus::BaselineOnly) {
            $output->writeln('  <comment>Baseline only: this subject is absent from the current analysis scope or result.</comment>');
        }

        foreach ($explanation->unidentifiedEntries as $entry) {
            $output->writeln('');
            $output->writeln(\sprintf(
                '  <comment>Unreadable baseline entry [%s] (channel %s): %s — %s</comment>',
                $entry->selector->value,
                $entry->channelKey ?? '(none)',
                $entry->reason->description(),
                $entry->detail,
            ));
        }

        if ($complete && $explanation->boundaries === []) {
            $output->writeln('');
            $output->writeln($explanation->status === BoundaryExplanationStatus::BaselineOnly
                ? '  <comment>The baseline names this subject, but no entry forms an applicable boundary.</comment>'
                : '  <comment>Nothing currently reports on this measured subject.</comment>');

            return;
        }

        $boundaries = $explanation->boundaries;
        usort($boundaries, static fn(EffectiveBoundary $left, EffectiveBoundary $right): int => strcmp(
            $left->identity->channel->code,
            $right->identity->channel->code,
        ));
        foreach ($boundaries as $boundary) {
            $output->writeln('');
            $output->writeln(\sprintf('  Channel: <info>%s</info>', $boundary->identity->channel->code));

            if ($boundary->identity->edge !== null) {
                $output->writeln(\sprintf('    Edge: %s', $boundary->identity->edge->target));
            }

            self::renderOccurrence($boundary, $output);

            $decision = ControlExplanation::forBoundary($boundary, $context);
            if ($decision !== null) {
                foreach ($decision->lines() as $line) {
                    $output->writeln('    ' . $line, OutputInterface::OUTPUT_RAW);
                }
            }
            $output->writeln(\sprintf('    baseline:      %s', self::describeBaseline($boundary->baseline, $missing, $complete, $decision !== null)));
            if ($decision !== null) {
                $output->writeln('    coverage:      ' . $boundary->now->state . ($boundary->now->reason === null ? '' : ' — ' . self::describeReason($boundary->now->reason)));
                continue;
            }
            $output->writeln(\sprintf('    now:           %s', self::describeCurrent($boundary)));
            $output->writeln(\sprintf('    qmx.yaml:      %s', self::describeConfigured($boundary)));
            $output->writeln(\sprintf('    annotation:    %s', self::describeAnnotation($boundary->annotation)));
        }
    }

    /**
     * The occurrence, and where its findings sit now, for an identity that
     * carries one: sections of one channel and subject then differ in more
     * than their numbers. A boundary nothing reports now has no location to
     * print, and its occurrence is the only handle left on it.
     */
    private static function renderOccurrence(EffectiveBoundary $boundary, OutputInterface $output): void
    {
        if ($boundary->identity->occurrenceKey === null) {
            return;
        }

        $output->writeln(\sprintf('    Occurrence: %s', $boundary->identity->occurrenceKey));
        if ($boundary->currentView !== null) {
            $output->writeln(\sprintf('    View: %s', $boundary->currentView));
        }

        if ($boundary->currentLocations !== []) {
            $output->writeln(\sprintf('    Reported at: %s', implode(', ', $boundary->currentLocations)));
        }
    }

    private static function describeBaseline(?EffectiveBoundaryBaselineSource $source, string $missing, bool $complete, bool $control): string
    {
        if ($source === null) {
            return $missing;
        }
        if ($source->inert !== null) {
            return \sprintf(
                'inert: not compared: %s (%s — %s) [%s]',
                $source->inert->reason->value,
                $source->inert->reason->description(),
                $source->inert->detail,
                $source->inert->selector->value,
            );
        }

        $level = $control && $source->accepted?->magnitudes !== null
            ? implode(', ', array_map(ControlExplanation::number(...), $source->accepted->magnitudes))
            : $source->accepted?->describe();
        if (!$complete) {
            return 'recorded ' . $level . ' (not compared: analysis incomplete)';
        }

        return \sprintf(
            'accepted %s%s%s',
            $level ?? '',
            $source->mode === BaselineEntryMode::Suppress ? ' (mode: suppress, accepted whatever is reported)' : '',
            self::VERDICTS[(string) $source->verdict] ?? '',
        );
    }

    private static function describeCurrent(EffectiveBoundary $boundary): string
    {
        $now = $boundary->now;

        return match ($now->state) {
            CurrentMeasurement::NOTHING_REPORTED => 'nothing reported',
            CurrentMeasurement::NOT_MEASURED => 'unmeasured (' . self::describeReason($now->reason) . ')',
            CurrentMeasurement::OUTSIDE_COVERAGE => "outside this run's coverage (" . self::describeReason($now->reason) . ')',
            CurrentMeasurement::LEVEL_NOT_REPORTED => \sprintf(
                'channel %s reports at %s — not at %s',
                $boundary->identity->channel->code,
                implode(', ', $now->declaredLevels),
                $now->subjectLevel,
            ),
            CurrentMeasurement::NOT_COMPARED => self::describeMeasurement($now) . ' — not compared: ' . self::describeReason($now->reason),
            default => self::describeMeasurement($now),
        };
    }

    private static function describeMeasurement(CurrentMeasurement $now): string
    {
        if ($now->membersWithoutMagnitude > 0) {
            return \sprintf('%d findings, %d without a finite magnitude', $now->count, $now->membersWithoutMagnitude);
        }
        if ($now->shape === 'magnitude') {
            return implode(', ', array_map(self::formatNumber(...), $now->magnitudes ?? []));
        }
        $unit = $now->shape === 'occurrence' ? 'occurrence' : 'finding';

        return $now->count . ' ' . $unit . ($now->count === 1 ? '' : 's');
    }

    private static function describeReason(?string $reason): string
    {
        $descriptions = [
            'producer-not-measured' => 'this invocation did not measure this channel at this subject level',
            'configured-value-unjudged' => 'the audit ran but could not judge this configured value',
            'analysis-incomplete' => 'analysis is incomplete',
            'paths-differ' => "this run's coverage differs from the recorded one",
            'exclusions-differ' => 'discovery exclusions differ from the recorded ones',
            'metadata-unknown' => 'project metadata is unknown',
            'magnitude-unavailable' => 'the group has members without a finite magnitude',
            'channel-not-declared' => 'the channel is not declared in this configuration',
        ];

        return $descriptions[$reason ?? ''] ?? $reason ?? 'the subject was not analyzed';
    }

    private static function describeConfigured(EffectiveBoundary $boundary): string
    {
        return $boundary->configuredThreshold === null
            ? '(not resolvable from configuration)'
            : self::formatNumber($boundary->configuredThreshold);
    }

    private static function describeAnnotation(?ThresholdOverride $annotation): string
    {
        if ($annotation === null) {
            return '(none)';
        }

        return \sprintf(
            '@qmx-threshold %s warning=%s error=%s',
            $annotation->rulePattern,
            $annotation->warning === null ? '(unchanged)' : self::formatNumber($annotation->warning),
            $annotation->error === null ? '(unchanged)' : self::formatNumber($annotation->error),
        );
    }

    private static function formatNumber(int|float $value): string
    {
        if (\is_int($value)) {
            return (string) $value;
        }

        // Trimming fractional zeros stops at the decimal point, leaving the integer part intact.
        return rtrim(rtrim(\sprintf('%.6F', $value), '0'), '.');
    }
}
