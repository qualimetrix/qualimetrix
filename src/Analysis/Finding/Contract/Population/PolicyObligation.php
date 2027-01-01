<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Population;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * @phpstan-type DirectionDeclaration array{
 *     category:'directions', view:string, from:string, to:string, roots:list<string>, relations:list<string>|null,
 *     source:string, grantSource:string, reserveSource:?string, reserve:?string
 * }
 */
final readonly class PolicyObligation
{
    /** @var DirectionDeclaration|null */
    public ?array $directionDeclaration;

    /**
     * @param DirectionDeclaration|null $directionDeclaration
     *
     * @qmx-threshold code-smell.constructor-overinjection warning=9 error=9 -- One immutable obligation retains its declaration when selection skips the validator. All eight fields travel together through preflight and execution.
     */
    public function __construct(
        public string $owner,
        public string $key,
        public FindingChannel $channel,
        public SymbolLevel $level,
        public string $label,
        public bool $local = false,
        public ?string $overrideReason = null,
        ?array $directionDeclaration = null,
    ) {
        if (trim($owner) === '' || trim($key) === '' || trim($label) === '' || ($overrideReason !== null && trim($overrideReason) === '')) {
            throw new LogicException('A policy obligation needs an owner, stable key, label and non-empty override reason when skipped.');
        }
        $this->directionDeclaration = $directionDeclaration === null ? null : self::copyDeclaration($directionDeclaration);
    }

    /**
     * Detach references before selection can bypass the validator and its ledger recording.
     *
     * @param DirectionDeclaration $entry
     *
     * @return DirectionDeclaration
     */
    private static function copyDeclaration(array $entry): array
    {
        $copy = static fn(string $value): string => $value;
        return [
            'category' => $entry['category'], 'view' => $entry['view'], 'from' => $entry['from'], 'to' => $entry['to'],
            'roots' => array_map($copy, $entry['roots']),
            'relations' => $entry['relations'] === null ? null : array_map($copy, $entry['relations']),
            'source' => $entry['source'], 'grantSource' => $entry['grantSource'],
            'reserveSource' => $entry['reserveSource'], 'reserve' => $entry['reserve'],
        ];
    }

    public function describe(): string
    {
        return "{$this->owner} / {$this->key} ({$this->label}) requires {$this->channel->code}:{$this->level->value}";
    }
}
