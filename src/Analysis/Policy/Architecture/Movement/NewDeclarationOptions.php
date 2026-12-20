<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement;

use Qualimetrix\Analysis\Finding\Contract\Rule\LevelGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\SymbolLevel;

final readonly class NewDeclarationOptions implements LevelGatedOptionsInterface
{
    public function __construct(
        public bool $enabled = true,
        public bool $reportNew = false,
    ) {}

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of(['report-new' => RuleOptionShape::boolean()->orNull()]);
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self(
            enabled: $config->boolean('enabled', true),
            reportNew: $config->boolean('report-new', false),
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function levelSwitch(SymbolLevel $level): ?array
    {
        return $level === SymbolLevel::Class_ ? ['key' => 'report-new', 'enabled' => $this->reportNew] : null;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return $this->enabled && $this->reportNew ? Severity::Info : null;
    }
}
