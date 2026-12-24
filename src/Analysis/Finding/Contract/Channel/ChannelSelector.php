<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Channel;

use Qualimetrix\Analysis\Finding\Contract\Rule\ChannelLevel\ChannelLevelSelector;
use Qualimetrix\Analysis\Finding\RuleConfiguration\Selection\RuleNameJudge;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * An authored selector over producers and channels, and how exactly it
 * addresses one of them. Every consumer that lets a more exact selector win
 * reads the same rank here.
 */
final readonly class ChannelSelector
{
    private function __construct(private ?ChannelLevelSelector $selector) {}

    /** Text that is not a selector addresses nothing; {@see problemWith()} says why. */
    public static function of(string $written): self
    {
        return new self(ChannelLevelSelector::tryParse($written));
    }

    /** Why the text addresses no declared producer or channel; null when it addresses one. */
    public static function problemWith(string $written, ChannelUniverseInterface $channels): ?string
    {
        return (new RuleNameJudge($channels->ruleNames()))->selector($written, $channels)?->summary;
    }

    /** Whether every channel the selector addresses reports a configuration error. */
    public function addressesOnlyConfigurationErrors(ChannelUniverseInterface $channels): bool
    {
        $level = $this->selector?->level();
        $addressed = [];
        foreach ($channels->ruleNames() as $producer) {
            foreach ($channels->channelsProducedBy($producer) as $channel) {
                if ($this->specificityFor($producer, $channel, $level) !== null) {
                    $addressed[] = $channels->declarationFor($channel);
                }
            }
        }

        return $addressed !== [] && array_all($addressed, static fn(?ChannelDeclaration $declaration): bool => $declaration?->isConfigurationError() === true);
    }

    /**
     * How exactly the selector addresses the cell, higher being more exact,
     * or null when it does not: a group, a group at one level, a producer,
     * a channel, a channel at one level.
     */
    public function specificityFor(string $producer, FindingChannel $channel, ?SymbolLevel $level): ?int
    {
        if ($this->selector === null) {
            return null;
        }
        if (!$this->selector->matches($channel->code, $level)) {
            return $this->producerMatch($producer);
        }
        if ($this->selector->channel()->selectsDescendantsOnly()) {
            return $this->selector->level() === null ? 1 : 2;
        }
        if ($this->selector->level() !== null) {
            return 5;
        }

        return $channel->code === $producer ? 3 : 4;
    }

    /** Separates nested groups of one rank: the longer name addresses less. */
    public function nameLength(): int
    {
        return $this->selector === null ? 0 : \strlen($this->selector->channel()->name());
    }

    private function producerMatch(string $producer): ?int
    {
        $selector = $this->selector;
        if ($selector === null || $selector->level() !== null || !$selector->channel()->matches($producer)) {
            return null;
        }

        return $selector->channel()->selectsDescendantsOnly() ? 1 : 3;
    }
}
