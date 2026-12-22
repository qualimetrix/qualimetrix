<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\GraphAdmission;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\SpellingReplay;

final readonly class GraphObservation
{
    /** @param array<string, 'declared'|'external'|'unresolved'> $statusByFold */
    private function __construct(
        public GraphInputEvidence $input,
        public array $statusByFold,
    ) {}

    public static function capture(
        GraphInputEvidence $input,
        ExternalClassSpellingInterface $closed,
        int $maxEntries,
        int $maxBytes,
    ): ?self {
        $facts = (new GraphAdmission($maxEntries, $maxBytes))->admit($input);
        if ($facts === null) {
            return null;
        }

        $statuses = SpellingReplay::verifiedStatuses($facts, $closed);

        return $statuses === null ? null : new self($facts, $statuses);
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
