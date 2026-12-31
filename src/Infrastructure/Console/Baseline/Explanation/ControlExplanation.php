<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use JsonSerializable;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Finding\Contract\Control\NamespaceDecision;
use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunContext;

/** Join the observed comparison with removals and the ceiling for this exact identity. */
final readonly class ControlExplanation implements JsonSerializable
{
    public string $channel;
    public string $level;
    public bool $complete;
    public string $eligibility;
    public ?string $reason;
    public bool $applied;
    public ?string $evaluation;
    /** @var array{axis: string, value: int|float, source: ConfigurationOrigin|string}|null */
    public ?array $next;
    public ?string $exclusion;
    public ?string $disposition;
    public ?string $baselineVerdict;
    public ?string $baselineReason;

    public function __construct(
        private NamespaceDecision $decision,
        BaselineRunContext $context,
        string $status,
        ?string $verdict,
        ?string $reason,
        int $count,
    ) {
        $this->channel = $decision->channel->code;
        $this->level = 'namespace';
        $this->complete = $context->coverage->analysis->isComplete();
        $this->evaluation = $this->complete ? $decision->evaluation : null;
        $this->applied = $this->evaluation !== null;
        $this->eligibility = $this->eligibility();
        $this->reason = $decision->failure['reason'] ?? ($this->eligibility === 'missing'
            ? ($status === 'baseline-only' ? 'subject-absent' : 'evidence-missing') : null);
        $this->next = $decision->band->next($this->evaluation);
        $this->baselineVerdict = $verdict;
        $this->baselineReason = $reason;
        $this->exclusion = $this->applied ? ($context->run->removals[$this->channel] ?? null) : null;
        $this->disposition = $this->disposition($count);
    }

    private function eligibility(): string
    {
        return match (true) {
            $this->decision->selection['state'] !== 'selected' => 'not-judged',
            !$this->complete => 'partial',
            $this->decision->failure['dataGap'] ?? false => 'missing',
            $this->decision->failure !== null => 'ineligible',
            $this->applied => 'evaluated',
            default => 'missing',
        };
    }

    private function disposition(int $count): ?string
    {
        return match (true) {
            !$this->applied => null,
            $this->evaluation === 'below' => 'quiet',
            $this->exclusion !== null => 'suppressed',
            $this->baselineVerdict === 'accepted' => 'accepted',
            $count > 0 => 'live',
            default => 'unknown',
        };
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'channel' => $this->channel,
            'level' => $this->level,
            'metric' => $this->decision->metric,
            'value' => $this->decision->value,
            'complete' => $this->complete,
            'selection' => $this->decision->selection['state'],
            'cause' => $this->decision->selection['cause'],
            ...$this->selectionDocument(),
            'eligibility' => $this->eligibility,
            'gate' => $this->decision->failure['gate'] ?? null,
            'reason' => $this->reason,
            'band' => [
                'warning' => $this->decision->band->warning,
                'error' => $this->decision->band->error,
                'selector' => $this->decision->band->selector,
                'minTypeCount' => $this->decision->band->minTypeCount,
                'minClassCount' => $this->decision->band->minClassCount,
                'includeNamespaces' => $this->decision->band->includeNamespaces,
                'warningSource' => AnswerDelivery::sourceDocument($this->decision->band->sources['warning']),
                'errorSource' => AnswerDelivery::sourceDocument($this->decision->band->sources['error']),
            ],
            'applied' => $this->applied,
            'evaluation' => $this->evaluation,
            'next' => $this->next === null ? null : [...$this->next, 'source' => AnswerDelivery::sourceDocument($this->next['source'])],
            'exclusion' => $this->exclusion,
            'disposition' => $this->disposition,
            'baselineVerdict' => $this->baselineVerdict,
            'baselineReason' => $this->baselineReason,
        ];
    }

    /** @return array<string, mixed> */
    private function selectionDocument(): array
    {
        $selection = $this->decision->band->selection;
        if ($selection === null) {
            return [];
        }
        $removed = [];
        foreach ($selection['removed'] as $selector => $source) {
            $removed[] = ['selector' => $selector, 'source' => AnswerDelivery::sourceDocument($source)];
        }
        return [
            'mode' => $selection['mode'],
            'modeSource' => AnswerDelivery::sourceDocument($selection['source']),
            'removed' => $removed,
            'fallbackIgnored' => $this->decision->band->outside,
        ];
    }

    /** @return iterable<string> */
    public function lines(): iterable
    {
        $failure = $this->decision->failure;
        $selection = $this->decision->selection;
        $value = $this->decision->value;
        yield 'own:           ' . ($value === null ? 'missing' : self::number($value)) . ($this->complete ? '' : ' (partial)');
        yield 'selection:     ' . $selection['state'] . ($selection['cause'] === null ? '' : ' — ' . AnswerDelivery::sourceText($selection['cause']));
        yield 'eligibility:   ' . $this->eligibility . ($this->reason === null ? '' : ' — ' . ($failure === null ? '' : $failure['gate'] . ': ') . $this->reason);
        yield from $this->limits();
        yield from $this->outcome();
    }

    /** @return iterable<string> */
    private function limits(): iterable
    {
        $band = $this->decision->band;
        if ($band->selection !== null) {
            yield 'mode:          ' . $band->selection['mode'] . ' (' . AnswerDelivery::sourceText($band->selection['source']) . ')';
            foreach ($band->selection['removed'] as $selector => $source) {
                yield 'removed:       ' . $selector . ' (' . AnswerDelivery::sourceText($source) . ')';
            }
        }
        if ($band->minClassCount !== null) {
            yield 'minimum:       ' . $band->minClassCount . ' own classes';
        }
        if ($band->minTypeCount !== null) {
            yield 'minimum:       ' . $band->minTypeCount . ' own types';
            yield 'include:       ' . ($band->includeNamespaces === [] ? 'project namespaces' : implode(', ', $band->includeNamespaces));
        }
        $label = $this->applied ? 'applied:       ' : 'configured:    ';
        yield ($band->outside ? 'ignored:       ' : $label) . ($band->selector ?? 'fallback')
            . ' warning=' . self::number($band->warning) . ' (' . AnswerDelivery::sourceText($band->sources['warning']) . ')'
            . ' error=' . self::number($band->error) . ' (' . AnswerDelivery::sourceText($band->sources['error']) . ')';
    }

    /** @return iterable<string> */
    private function outcome(): iterable
    {
        if ($this->evaluation !== null) {
            yield 'evaluation:    ' . ($this->evaluation === 'below' ? 'below warning' : $this->evaluation);
            yield 'disposition:   ' . $this->disposition . ($this->exclusion === null ? '' : ' — ' . $this->exclusion);
        }
        if ($this->next !== null) {
            yield 'next:          ' . $this->next['axis'] . ' at ' . self::number($this->next['value']) . ' (' . AnswerDelivery::sourceText($this->next['source']) . ')';
        }
    }

    public static function number(int|float $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR);
    }
}
