<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;

abstract readonly class NamespaceBand extends NamespaceThresholds implements LevelOptionsInterface
{
    /** @param array{warning: string, error: string} $sources */
    abstract protected function selected(int $warning, int $error, string $selector, array $sources): static;

    /** @param array{warning: string, error: string} $sources */
    public function __construct(
        public int $warning,
        public int $error,
        public NamespaceLimits $limits,
        protected ?string $selector,
        array $sources,
    ) {
        parent::__construct($sources);
    }

    protected static function limited(ResolvedRuleOptionValues $config, NamespaceLimits $limits): bool
    {
        return $limits->entries !== [] || $config->node('warning') !== null || $config->node('error') !== null;
    }

    /** @return array{minClassCount?: int} */
    abstract protected function minimum(): array;

    protected function comparison(): array
    {
        return ['warning' => $this->warning, 'error' => $this->error, 'selector' => $this->selector, ...$this->minimum()];
    }

    public function hasEnabledLimits(): bool
    {
        return $this->isEnabled() && $this->limits->entries !== [];
    }

    /** @return list<string> */
    public function limitHeads(): array
    {
        return $this->limits->heads();
    }

    public function forNamespace(string $name): static
    {
        $limit = $this->limits->winner($name);
        return $limit === null ? $this : $this->selected(
            $limit->warning,
            $limit->error,
            $limit->pattern->definition->display(),
            ['warning' => $limit->warningSource, 'error' => $limit->errorSource],
        );
    }

    protected function selectedFor(string $namespace): self
    {
        return $this->forNamespace($namespace);
    }

    public function suffix(): string
    {
        return $this->selector === null ? '' : ' (limit: ' . $this->selector . ')';
    }
}
