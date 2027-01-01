<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Population;

/**
 * @phpstan-type Breach array{reference:string, channel:string, message:string, path:string, line:?int}
 * @phpstan-type RootEvidence array{view:string, root:string, file:string, reason:string, source:string, status:string}
 * @phpstan-type DirectionSite array{declaration:string, target:string, file:string, line:int, kind:string}
 * @phpstan-type DirectionEvidence array{
 *     category:'directions', view:string, from:string, to:string, roots:list<string>, relations:list<string>|null,
 *     source:string, grantSource:string, reserveSource:?string, reserve:?string, omissions:list<string>,
 *     status:'witnessed'|'unknown'|'exempt'|'unused'|'stale-reference', partialRanking:bool, site:DirectionSite|null
 * }
 * @phpstan-type Evidence RootEvidence|DirectionEvidence
 * @phpstan-type Answer array{obligation:PolicyObligation, state:'evaluated'|'skipped'|'unjudged', reasons:list<string>, breaches:list<Breach>, outside?:int, evidence?:list<Evidence>}
 */
final readonly class PolicyCoverage
{
    public int $required;
    public int $evaluated;
    public int $skipped;
    public int $unjudged;
    public bool $complete;

    /**
     * @param list<string> $sources
     * @param list<Answer> $answers
     */
    public function __construct(public array $sources, public array $answers)
    {
        $counts = ['evaluated' => 0, 'skipped' => 0, 'unjudged' => 0];
        foreach ($answers as $answer) {
            if (!$answer['obligation']->local) {
                ++$counts[$answer['state']];
            }
        }
        $this->required = array_sum($counts);
        $this->evaluated = $counts['evaluated'];
        $this->skipped = $counts['skipped'];
        $this->unjudged = $counts['unjudged'];
        $this->complete = $this->required > 0 && $this->required === $this->evaluated;
    }

    /** @return list<string> */
    public function conflicts(): array
    {
        $conflicts = [];
        foreach ($this->answers as $answer) {
            if ($answer['state'] === 'skipped' && !$answer['obligation']->local) {
                $conflicts[] = $answer['obligation']->describe() . ': ' . implode('; ', $answer['reasons']);
            }
        }
        return $conflicts;
    }
}
