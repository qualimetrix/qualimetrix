<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Population;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Core\Symbol\SymbolLevel;

final class PopulationSession
{
    private readonly PopulationTrace $trace;

    /** @var array<string, bool> */
    private array $published = [];

    public private(set) ?PolicyLedger $policy = null;

    public private(set) ?LimitWatch $limitWatch = null;

    /** @param Closure(string, FindingChannel, SymbolLevel, ?string): bool $publishes */
    public function __construct(
        private readonly Closure $publishes,
        private readonly ?string $addressedProducer = null,
    ) {
        $this->trace = new PopulationTrace();
    }

    /** @param Closure(FindingChannel): bool $validatorChannel */
    public function trackPolicy(\Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage $seed, Closure $validatorChannel): void
    {
        if ($this->addressedProducer === null) {
            $this->policy = new PolicyLedger($seed, $validatorChannel);
        }
    }

    /** Set before the first rule runs; without it this execution reports no limits. */
    public function watchLimits(?LimitWatch $watch): void
    {
        $this->limitWatch = $watch;
    }

    public function requiresEvidence(string $producer, FindingChannel $channel, SymbolLevel $level): bool
    {
        return ($this->addressedProducer === null || $producer === $this->addressedProducer)
            && $this->published($producer, $channel, $level);
    }

    private function published(string $producer, FindingChannel $channel, SymbolLevel $level): bool
    {
        $coordinate = \strlen($producer) . ":" . $producer . \strlen($channel->code) . ":" . $channel->code . "\0" . $level->value;
        return $this->published[$coordinate] ??= ($this->publishes)($producer, $channel, $level, $this->addressedProducer);
    }

    public function record(string $producer, FindingChannel $channel, SymbolLevel $level, PopulationIdentity $identity, ChannelDeclaration $declaration, ?string $failedGateId, ?string $reason, bool $dataGap = true): void
    {
        if (!$this->published($producer, $channel, $level)) {
            return;
        }
        $gates = $declaration->gatesFor($channel, $level);
        if ($failedGateId === null) {
            $this->assertHealthyOutcome($gates, $identity, $reason);
        } else {
            $this->assertFailedOutcome($gates, $identity, $failedGateId, $reason);
        }
        $this->trace->record($producer, $channel, $level, $identity, $failedGateId, $reason, $dataGap);
    }

    /** @param list<PopulationGate> $gates */
    private function assertHealthyOutcome(array $gates, PopulationIdentity $identity, ?string $reason): void
    {
        if ($reason !== null || ($gates !== [] && $identity->unit !== $gates[0]->unit)) {
            throw new LogicException('Healthy population result has an invalid reason or member unit.');
        }
    }

    /** @param list<PopulationGate> $gates */
    private function assertFailedOutcome(array $gates, PopulationIdentity $identity, string $failedGateId, ?string $reason): void
    {
        $failed = array_find($gates, static fn($gate): bool => $gate->id === $failedGateId);
        if ($failed === null || $reason === null || trim($reason) === ''
            || $identity->unit !== ($failed->failureUnit ?? $failed->unit)) {
            throw new LogicException('Population failure must use its declared gate, reason and failed unit.');
        }
    }

    public function freeze(): JudgedPopulation
    {
        $population = $this->trace->freeze();
        return $this->policy === null ? $population : $population->withPolicy($this->policy->freeze());
    }
}
