<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use JsonSerializable;
use Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceDecision;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\EffectiveBoundary;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunContext;

/** Join the observed comparison with removals and the ceiling for this exact identity. */
final readonly class ControlExplanation implements JsonSerializable
{
    public string $channel;
    public string $level;
    public bool $complete;
    public string $eligibility;
    public bool $applied;
    public ?string $evaluation;
    /** @var array{axis: string, value: int|float, source: string}|null */
    public ?array $next;
    public ?string $exclusion;
    public ?string $disposition;
    public ?string $baselineVerdict;
    public ?string $baselineReason;

    public static function forBoundary(EffectiveBoundary $boundary, BaselineRunContext $context): ?self
    {
        $id = $boundary->identity;
        $decision = $context->result()->ruleExecution->decisions[$id->channel->code] ?? null;
        if ($decision === null || $decision->subject !== $id->subjectKey || $id->occurrenceKey !== null || $id->edge !== null) {
            return null;
        }

        return new self($decision, $boundary, $context);
    }

    private function __construct(private NamespaceDecision $decision, EffectiveBoundary $boundary, BaselineRunContext $context)
    {
        $this->channel = $decision->channel->code;
        $this->level = SymbolLevel::Namespace_->value;
        $this->complete = $context->coverage->analysis->isComplete();
        $this->evaluation = $this->complete ? $decision->evaluation : null;
        $this->applied = $this->evaluation !== null;
        $this->eligibility = match (true) {
            $decision->selection['state'] !== 'selected' => 'not-judged',
            !$this->complete => 'partial',
            $decision->failure['dataGap'] ?? false => 'missing',
            $decision->failure !== null => 'ineligible',
            $this->applied => 'evaluated',
            default => 'missing',
        };
        $this->next = $decision->band->next($this->evaluation);
        $this->baselineVerdict = $boundary->baseline?->comparison();
        $this->baselineReason = $boundary->baseline?->reason;
        $this->exclusion = $this->applied ? ($context->run->removals[$boundary->identity->key()] ?? null) : null;
        $this->disposition = match (true) {
            !$this->applied => null,
            $this->evaluation === 'below' => 'quiet',
            $this->exclusion !== null => 'suppressed',
            $this->baselineVerdict === 'accepted' => 'accepted',
            $boundary->now->count > 0 => 'live',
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
            'eligibility' => $this->eligibility,
            'gate' => $this->decision->failure['gate'] ?? null,
            'reason' => $this->decision->failure['reason'] ?? null,
            'band' => $this->decision->band,
            'applied' => $this->applied,
            'evaluation' => $this->evaluation,
            'next' => $this->next,
            'exclusion' => $this->exclusion,
            'disposition' => $this->disposition,
            'baselineVerdict' => $this->baselineVerdict,
            'baselineReason' => $this->baselineReason,
        ];
    }

    /** @return iterable<string> */
    public function lines(): iterable
    {
        $band = $this->decision->band;
        $failure = $this->decision->failure;
        $selection = $this->decision->selection;
        $value = $this->decision->value;
        yield 'own:           ' . ($value === null ? 'missing' : self::number($value)) . ($this->complete ? '' : ' (partial)');
        yield 'selection:     ' . $selection['state'] . ($selection['cause'] === null ? '' : ' — ' . $selection['cause']);
        yield 'eligibility:   ' . $this->eligibility . ($failure === null ? '' : ' — ' . $failure['gate'] . ': ' . $failure['reason']);
        if ($band->minClassCount !== null) {
            yield 'minimum:       ' . $band->minClassCount . ' own classes';
        }
        if ($band->minTypeCount !== null) {
            yield 'minimum:       ' . $band->minTypeCount . ' own types';
            yield 'include:       ' . ($band->includeNamespaces === [] ? 'project namespaces' : implode(', ', $band->includeNamespaces));
        }
        yield ($this->applied ? 'applied:       ' : 'configured:    ') . ($band->selector ?? 'fallback')
            . ' warning=' . self::number($band->warning) . ' (' . $band->warningSource . ')'
            . ' error=' . self::number($band->error) . ' (' . $band->errorSource . ')';
        if ($this->evaluation !== null) {
            yield 'evaluation:    ' . ($this->evaluation === 'below' ? 'below warning' : $this->evaluation);
            yield 'disposition:   ' . $this->disposition . ($this->exclusion === null ? '' : ' — ' . $this->exclusion);
        }
        if ($this->next !== null) {
            yield 'next:          ' . $this->next['axis'] . ' at ' . self::number($this->next['value']) . ' (' . $this->next['source'] . ')';
        }
    }

    public static function number(int|float $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR);
    }
}
