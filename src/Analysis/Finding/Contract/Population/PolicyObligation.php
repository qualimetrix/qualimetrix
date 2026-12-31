<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Population;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Core\Symbol\SymbolLevel;

final readonly class PolicyObligation
{
    public function __construct(
        public string $owner,
        public string $key,
        public FindingChannel $channel,
        public SymbolLevel $level,
        public string $label,
        public bool $local = false,
        public ?string $overrideReason = null,
    ) {
        if (trim($owner) === '' || trim($key) === '' || trim($label) === '' || ($overrideReason !== null && trim($overrideReason) === '')) {
            throw new LogicException('A policy obligation needs an owner, stable key, label and non-empty override reason when skipped.');
        }
    }

    public function describe(): string
    {
        return "{$this->owner} / {$this->key} ({$this->label}) requires {$this->channel->code}:{$this->level->value}";
    }
}
