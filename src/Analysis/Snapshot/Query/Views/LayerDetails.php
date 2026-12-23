<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Views;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;

/**
 * @phpstan-import-type Criteria from EvidenceLimit
 * @phpstan-import-type Names from EvidenceLimit
 *
 * @phpstan-type Evaluation array{matched:Criteria,undecidable:Names}
 * @phpstan-type Alternative array{side:string,kind:string,position:int,value:string,outcome:string}
 * @phpstan-type Exposure array{position:int,pattern:string,matches:bool}
 * @phpstan-type Layer array{
 *     layer:string,declaration:string,lifecycle:string,matched:bool,matchedCriteria:Criteria,excluded:bool,undecided:bool,
 *     positive:string,positiveMode:string,positiveCriteria:Evaluation,exclusion:?string,exclusionMode:?string,
 *     exclusionCriteria:?Evaluation,exclusionApplied:bool,exposed:bool,exposureDeclared:bool,
 *     alternatives:array{items:list<Alternative>,omitted:int},exposures:array{items:list<Exposure>,omitted:int}
 * }
 */
final readonly class LayerDetails
{
    public function __construct(private EvidenceLimit $preview) {}

    /** @return array{items:list<Layer>,omitted:int} */
    public function layers(AssignmentEvidence $facts, string $class, string $view): array
    {
        return $this->preview->project(
            $facts->definitions($view),
            fn(array $definition, int $index): array => $this->layer($definition, $facts->explain($class, $view, $index)),
        );
    }

    /**
     * @param array<string,mixed> $definition
     * @param array<string,mixed> $answer
     *
     * @return Layer
     */
    private function layer(array $definition, array $answer): array
    {
        return [
            'layer' => $answer['layerName'],
            'declaration' => $definition['declaration'],
            'lifecycle' => $definition['lifecycle'],
            'matched' => $answer['matched'],
            'matchedCriteria' => $this->preview->criteria($answer['matchedCriteria']),
            'excluded' => $answer['excluded'],
            'undecided' => $answer['undecided'],
            'positive' => $answer['positive'],
            'positiveMode' => $definition['membership']['mode'],
            'positiveCriteria' => $this->evaluation($answer['positiveCriteria']),
            'exclusion' => $answer['exclusion'],
            'exclusionMode' => $definition['exclude']['mode'] ?? null,
            'exclusionCriteria' => $answer['exclusionCriteria'] === null ? null : $this->evaluation($answer['exclusionCriteria']),
            'exclusionApplied' => $answer['exclusionApplied'],
            'exposed' => $answer['exposed'],
            'exposureDeclared' => $definition['exposes'] !== null,
            'alternatives' => $this->preview->project($answer['alternatives'], self::alternative(...)),
            'exposures' => $this->preview->project($answer['exposures'], self::exposure(...)),
        ];
    }

    /**
     * @param array<string,mixed> $side
     *
     * @return Evaluation
     */
    private function evaluation(array $side): array
    {
        return [
            'matched' => $this->preview->criteria($side['matched']),
            'undecidable' => $this->preview->names($side['undecidable']),
        ];
    }

    /**
     * @param array<string,mixed> $value
     *
     * @return Alternative
     */
    private static function alternative(array $value): array
    {
        return [
            'side' => $value['side'],
            'kind' => $value['kind'],
            'position' => $value['position'],
            'value' => $value['value'],
            'outcome' => $value['outcome'],
        ];
    }

    /**
     * @param array<string,mixed> $value
     *
     * @return Exposure
     */
    private static function exposure(array $value): array
    {
        return ['position' => $value['position'], 'pattern' => $value['pattern'], 'matches' => $value['matches']];
    }
}
