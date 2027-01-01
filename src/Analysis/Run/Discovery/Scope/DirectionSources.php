<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\DirectionScopeEvidence;

/** Per-winner uncertainty survives until accepted parser observations can be joined. */
final class DirectionSources
{
    public readonly DirectionCoverage $coverage;
    public private(set) ?string $problem = null;
    /** @var array<string,true> */
    private array $verified = [];
    /** @var array<string,true> */
    public private(set) array $changed = [];

    /** @param Closure(string,string):bool $admit */
    public function __construct(private readonly Closure $admit)
    {
        $this->coverage = new DirectionCoverage($admit);
    }

    public function fail(string $message): void
    {
        $this->problem ??= $message;
    }

    public function changed(string $name): void
    {
        $this->changed[$name] = true;
        $this->fail('A candidate route changed after selection.');
    }

    public function verified(string $name): void
    {
        if (($this->admit)('', $name)) {
            $this->verified[$name] = true;
        } else {
            $this->coverage->gap('Verified source index limit reached.');
        }
    }

    public function evidence(): DirectionScopeEvidence
    {
        if (!$this->coverage->observed) {
            return new DirectionScopeEvidence('Composer coverage was not observed.', [], []);
        }

        return new DirectionScopeEvidence($this->coverage->problem, $this->verified, $this->coverage->omissions);
    }
}
