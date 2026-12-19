<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerEdge;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Severity;

trait LayerEdgeOptions
{
    public function __construct(
        public readonly bool $enabled = true,
        public readonly Severity $severity = Severity::Warning,
    ) {}

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self(
            enabled: $config->boolean('enabled', true),
            severity: Severity::from(strtolower($config->text('severity', Severity::Warning->value))),
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return $this->enabled ? $this->severity : null;
    }
}
