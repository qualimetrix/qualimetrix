<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;

final readonly class NamespaceSelection
{
    /** @param array<string, ConfigurationOrigin> $removed */
    public function __construct(
        public string $mode = 'all',
        public ConfigurationOrigin|string $source = 'default',
        public array $removed = [],
    ) {}

    public function validate(ResolvedRuleOptionValues $config): void
    {
        $level = $config->atLevel('namespace');
        $mode = $level->node('selection');
        foreach ($level->map('limits')?->entries() ?? [] as $record) {
            if (!$record instanceof ResolvedMapInterface) {
                continue;
            }
            if ($mode === null) {
                $record->refuse("Named limits require rules.{$config->producer}.namespace.selection: all (include fallback) or named (matching namespaces only).");
            }
            return;
        }
        if ($this->mode === 'named') {
            $last = array_key_last($this->removed);
            $detail = $last === null ? '' : " Last limit removed: $last in " . $this->removed[$last]->describe() . '.';
            $mode?->refuse("rules.{$config->producer}.namespace.selection: named requires at least one effective limit." . $detail);
        }
    }
}
