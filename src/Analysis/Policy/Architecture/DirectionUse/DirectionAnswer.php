<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\DirectionUse;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse\DirectionWitness;
use Qualimetrix\Analysis\Policy\Architecture\View\PolicySource;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

/** @phpstan-import-type DirectionEvidence from PolicyCoverage */
final readonly class DirectionAnswer
{
    public function __construct(private string $view, private DirectionWitness $question) {}

    /**
     * @param list<string> $omissions
     *
     * @return list<Finding>
     */
    public function publish(AnalysisContext $context, string $key, array $omissions): array
    {
        $question = $this->question;
        $use = $question->selection;
        \assert($use->source !== null && $use->grantSource !== null);
        $site = $question->site();
        $reasons = $breaches = [];
        if ($question->used) {
            $status = 'witnessed';
            if ($site === null) {
                $status = 'unknown';
                $reasons[] = 'Use is proven but no complete site fits the direction report.';
            }
            if ($use->reserve !== null) {
                $breaches[] = $this->breach('stale-reserve', 'A qualifying dependency makes the reserve obsolete.');
            }
        } elseif ($question->stale) {
            $status = 'stale-reference';
            $breaches[] = $this->breach($status, 'The target instance was not produced by its template.');
        } elseif ($question->uncertainty !== null) {
            $status = 'unknown';
            $reasons[] = PolicySource::printable($question->uncertainty);
        } elseif ($use->reserve !== null) {
            $status = 'exempt';
        } else {
            $status = 'unused';
            $breaches[] = $this->breach($status, 'No eligible dependency uses this permission.');
        }
        $entry = [
            'category' => 'directions', 'view' => $this->view, 'from' => $use->from, 'to' => $use->to,
            'roots' => $use->roots, 'relations' => $use->relations,
            'source' => PolicySource::position($use->source), 'grantSource' => PolicySource::position($use->grantSource),
            'reserveSource' => $use->reserveSource === null ? null : PolicySource::position($use->reserveSource),
            'reserve' => $use->reserve, 'omissions' => $omissions, 'status' => $status,
            'partialRanking' => $question->partialRanking, 'site' => $site,
        ];
        $context->recordPolicy(DirectionUseRule::NAME, $key, $reasons, $breaches, evidence: [$entry]);
        return $breaches;
    }

    private function breach(string $kind, string $detail): Finding
    {
        $use = $this->question->selection;
        $project = SymbolPath::forProject();
        $channel = DirectionUseRule::NAME;
        $label = "View \"$this->view\", direction {$use->from} → {$use->to}";

        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate($project),
            symbolPath: $project,
            ruleName: $channel,
            code: $channel,
            message: PolicySource::printable("$label: $detail"),
            severity: Severity::Error,
            occurrenceKey: OccurrenceKey::semantic($channel, [
                'view' => $this->view, 'from' => $use->from, 'to' => $use->to, 'kind' => $kind,
            ]),
        );
    }
}
