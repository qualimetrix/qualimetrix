<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Evidence\Coupling\Configuration\NamespaceThresholds;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Core\Symbol\MetricSubject;

abstract readonly class NamespaceBand extends NamespaceThresholds implements LevelOptionsInterface
{
    abstract protected static function configured(ResolvedRuleOptionValues $config, int $warning, int $error, NamespaceLimits $limits): static;

    abstract protected function selected(int $warning, int $error, NamespaceLimits $limits): static;

    public function __construct(
        public int $warning,
        public int $error,
        public NamespaceLimits $limits,
    ) {}

    protected static function limited(ResolvedRuleOptionValues $config, NamespaceLimits $limits): bool
    {
        return $limits->entries !== [] || $config->node('warning') !== null || $config->node('error') !== null;
    }

    /** @return array{minClassCount?: int} */
    abstract protected function minimum(): array;

    protected function comparison(?string $namespace): array
    {
        $band = $namespace === null ? $this : ($this->forNamespace($namespace) ?? $this);
        $selection = $band->limits->selection;
        return [
            'warning' => $band->warning,
            'error' => $band->error,
            'sources' => $band->limits->sources,
            'selection' => [
                'mode' => $selection->mode,
                'source' => $selection->source,
                'removed' => $selection->removed,
                'selector' => $band->limits->selector,
            ],
            ...$band->minimum(),
        ];
    }

    public function hasEnabledLimits(): bool
    {
        return $this->isEnabled() && $this->limits->entries !== [];
    }

    public function validateSelection(ResolvedRuleOptionValues $config): void
    {
        if ($this->isEnabled() && $config->boolean('enabled', true)) {
            $this->limits->selection->validate($config);
        }
    }

    /** @return list<string> */
    public function limitHeads(): array
    {
        return $this->limits->heads();
    }

    public function forSubject(AnalysisContext $context, string $owner, MetricSubject $subject): ?static
    {
        $selected = $this->forNamespace($subject->toSymbolPath()->namespace ?? '');
        $context->limitWatch()?->observation?->recordBand($owner, $subject, $selected ?? $this);
        return $selected;
    }

    public function forNamespace(string $name): ?static
    {
        $limit = $this->limits->winner($name);
        if ($limit === null) {
            return $this->limits->selection->mode === 'named' ? null : $this;
        }
        return $this->selected(
            $limit->warning,
            $limit->error,
            new NamespaceLimits([], $limit->sources, $limit->pattern->definition->display(), $this->limits->selection),
        );
    }

    public function suffix(): string
    {
        return $this->limits->selector === null ? '' : ' (limit: ' . $this->limits->selector . ')';
    }
}
