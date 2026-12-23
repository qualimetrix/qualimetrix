<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Views;

/**
 * @phpstan-import-type Criteria from EvidenceLimit
 * @phpstan-import-type Names from EvidenceLimit
 *
 * @phpstan-type MatchInfo array{layer:string,position:int,criteria:Criteria}
 * @phpstan-type Additional array{items:list<MatchInfo>,omitted:int}
 * @phpstan-type Shadows array{items:list<array{layer:string,position:int,criteria:Criteria,exemption:?string}>,omitted:int}
 * @phpstan-type Assignment array{
 *     fqn:string,view:string,edgeEndOnly:bool,hasLayers:bool,provisional:bool,
 *     assigned:?MatchInfo,firstEstablished:?string,contendingMatches:Additional,shadowed:Shadows,shadowedBy:?string,
 *     undecided:Names,contenders:Names,chainStopsAt:Names,unansweredExcludes:Names,excluded:Names
 * }
 */
final readonly class AssignmentSummary
{
    public function __construct(private EvidenceLimit $preview) {}

    /**
     * @param array<string,mixed> $row
     * @param array{hasDeclaredEntries:bool,provisional:bool,...} $metadata
     *
     * @return Assignment
     */
    public function project(array $row, array $metadata): array
    {
        $matches = $row['matches'];
        $verdicts = $row['shadowVerdicts'];
        [$contending, $shadowed] = $this->additional($matches, $verdicts);

        return [
            'fqn' => $row['observedName'],
            'view' => $row['viewName'],
            'edgeEndOnly' => $row['edgeEndOnly'],
            'hasLayers' => $metadata['hasDeclaredEntries'],
            'provisional' => $metadata['provisional'],
            'assigned' => isset($matches[0]) ? $this->match($matches[0], 0) : null,
            'firstEstablished' => $row['established'][0]['layerName'] ?? null,
            'contendingMatches' => $contending,
            'shadowed' => $shadowed,
            'shadowedBy' => $verdicts[0]['earlier'] ?? null,
            'undecided' => $this->preview->names($row['undecided']),
            'contenders' => $this->preview->names($row['contenders']),
            'chainStopsAt' => $this->preview->names($row['chainStopsAt']),
            'unansweredExcludes' => $this->preview->names($row['unansweredExcludes']),
            'excluded' => $this->preview->names($row['excluded']),
        ];
    }

    /**
     * Verdicts are an ordered subsequence of matches. A match with an unanswered
     * exclusion can precede the first established match or follow a shadow.
     *
     * @param list<array<string,mixed>> $matches
     * @param list<array{later:string,exemption:?string,...}> $verdicts
     *
     * @return array{Additional,Shadows}
     */
    private function additional(array $matches, array $verdicts): array
    {
        $contending = $shadowed = [];
        $next = 0;
        for ($i = 1; isset($matches[$i]); ++$i) {
            $match = $matches[$i];
            $verdict = $verdicts[$next] ?? null;
            if ($verdict !== null && $verdict['later'] === $match['layerName']) {
                if ($next < $this->preview->limit) {
                    $shadowed[] = $this->match($match, $i) + ['exemption' => $verdict['exemption']];
                }
                ++$next;
            } elseif (\count($contending) < $this->preview->limit) {
                $contending[] = $this->match($match, $i);
            }
        }

        return [
            ['items' => $contending, 'omitted' => max(0, \count($matches) - 1 - $next - \count($contending))],
            ['items' => $shadowed, 'omitted' => $next - \count($shadowed)],
        ];
    }

    /**
     * @param array<string,mixed> $match
     *
     * @return MatchInfo
     */
    private function match(array $match, int $position): array
    {
        return [
            'layer' => $match['layerName'],
            'position' => $position,
            'criteria' => $this->preview->criteria($match['matchedCriteria']),
        ];
    }
}
