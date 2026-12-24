<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\EntryPoint;

use Qualimetrix\Analysis\Finding\Contract\Rule\LevelGatedOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\SymbolLevel;

final readonly class UnreachedDeclarationOptions implements LevelGatedOptionsInterface
{
    public function __construct(public bool $enabled = false) {}

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([]);
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self($config->node('enabled') !== null && $config->boolean('enabled', false));
    }

    public function levelSwitch(SymbolLevel $level): ?array
    {
        return $level === SymbolLevel::Class_ ? ['key' => 'enabled', 'enabled' => $this->enabled] : null;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return $this->enabled ? Severity::Info : null;
    }
}
