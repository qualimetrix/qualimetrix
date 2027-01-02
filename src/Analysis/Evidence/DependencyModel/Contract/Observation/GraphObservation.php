<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyIdentityCanonicalizer;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\GraphAdmission;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\SpellingReplay;

final readonly class GraphObservation
{
    /** @param array<string, 'declared'|'external'|'unresolved'> $statusByFold */
    private function __construct(
        public GraphInputEvidence $input,
        public array $statusByFold,
    ) {}

    /** @param (Closure(int):void)|null $checkpoint */
    public static function capture(
        GraphInputEvidence $input,
        ExternalClassSpellingInterface $closed,
        int $maxEntries,
        int $maxBytes,
        ?Closure $checkpoint = null,
    ): ?self {
        $growth = $checkpoint === null ? null : new GraphGrowth($checkpoint);
        $facts = (new GraphAdmission($maxEntries, $maxBytes, $growth))->admit($input);
        if ($facts === null) {
            return null;
        }

        $replay = new SpellingReplay($facts->lookups, $closed, $growth);
        $canonical = (new DependencyIdentityCanonicalizer($replay, $growth))->spellings($facts->dependencies, $facts->declarations);
        if (!$replay->exhausted() || $canonical !== $facts->canonicalByFold) {
            return null;
        }
        unset($canonical);

        return new self($facts, $replay->statuses($facts));
    }

    /**
     * Capture already verified the spelling decisions; assignment checks need no mixed-spelling diagnostics.
     *
     * @param (Closure(int):void)|null $checkpoint Imminent allocation in bytes, or zero to check current usage.
     */
    public function facts(?Closure $checkpoint = null): DependencyFactsInterface
    {
        $growth = $checkpoint === null ? null : new GraphGrowth($checkpoint);

        return self::project($this->input, $growth);
    }

    /** @internal Apply the same ordinary projection to a verified graph or an admitted source slice. */
    public static function project(GraphInputEvidence $input, ?GraphGrowth $growth): DependencyFactsInterface
    {
        return DependencyGraphBuilder::facts($input, $growth);
    }

    public function graph(): DependencyGraphInterface
    {
        $replay = new SpellingReplay($this->input->lookups);
        $build = (new DependencyGraphBuilder($replay))->build($this->input->dependencies, $this->input->declarations);
        if (!$replay->exhausted()) {
            throw new LogicException('Verified graph spelling sequence changed during replay.');
        }

        return $build->graph;
    }
}
