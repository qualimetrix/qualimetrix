<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Prose;

use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\Population\RuleAbstention;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Publication\PublishedUtf8;

/**
 * @phpstan-import-type Answer from PolicyCoverage
 * @phpstan-import-type DirectionEvidence from PolicyCoverage
 * @phpstan-import-type DirectionDeclaration from \Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation
 */
final readonly class RuleAbstentionNarrator
{
    /** @return list<RuleAbstention> */
    public static function dataGaps(JudgedPopulation $population): array
    {
        return array_values(array_filter($population->abstentions(), static fn(RuleAbstention $absence): bool => $absence->dataGap));
    }

    /** @return list<string> */
    public static function lines(Report $report): array
    {
        $abstentions = self::dataGaps($report->population);
        $policy = self::policyLines($report);
        return $abstentions === [] ? $policy : [...$policy, self::counts($report)];
    }

    /** @return list<string> */
    public static function verboseLines(Report $report): array
    {
        return [...self::lines($report), ...array_map(self::group(...), $report->population->abstentions())];
    }

    /** @return list<string> */
    private static function policyLines(Report $report): array
    {
        $policy = $report->population->policy;
        if ($policy === null) {
            return [];
        }
        $lines = [PublishedUtf8::singleLine(\sprintf('Policy (source: %s): required: %d, evaluated: %d, skipped: %d, unjudged: %d', implode(', ', $policy->sources), $policy->required, $policy->evaluated, $policy->skipped, $policy->unjudged))];
        foreach ($policy->answers as $answer) {
            $item = $answer['obligation'];
            $prefix = '  ' . ($item->local ? 'Local ' : '') . $item->describe() . ' — ';
            foreach (self::details($answer) as $detail) {
                $lines[] = PublishedUtf8::singleLine($prefix . $detail);
                // Project-wide details share one potentially large policy label.
                if ($item->level === SymbolLevel::Project) {
                    $prefix = '    ';
                }
            }
        }
        return $lines;
    }

    /**
     * @param Answer $answer
     *
     * @return iterable<string>
     */
    private static function details(array $answer): iterable
    {
        if (($answer['outside'] ?? 0) > 0) {
            yield "outside selection: {$answer['outside']}";
        }
        foreach ($answer['reasons'] as $reason) {
            yield "{$answer['state']}: $reason";
        }
        foreach ($answer['breaches'] as $breach) {
            $place = self::place($breach['path'], $breach['line']);
            yield "{$breach['reference']}$place: {$breach['message']}";
        }
        yield from self::observations($answer);
    }

    /**
     * @param Answer $answer
     *
     * @return iterable<string>
     */
    private static function observations(array $answer): iterable
    {
        $declaration = $answer['obligation']->directionDeclaration;
        if ($answer['state'] === 'skipped' && $declaration !== null) {
            yield 'declaration: ' . self::directionFields($declaration);
        }
        foreach ($answer['evidence'] ?? [] as $entry) {
            if (isset($entry['category'])) {
                yield self::direction($entry);
                continue;
            }
            yield "evidence: {$entry['status']}; view: {$entry['view']}; root: {$entry['root']}; file: {$entry['file']}; reason: {$entry['reason']}; source: {$entry['source']}";
        }
    }

    /** @param DirectionDeclaration|DirectionEvidence $entry */
    private static function directionFields(array $entry): string
    {
        $line = "view: {$entry['view']}; directions: {$entry['from']} -> {$entry['to']}"
            . '; scope: internal static references; roots: ' . implode(', ', $entry['roots'])
            . '; relations: ' . ($entry['relations'] === null ? 'all' : implode(', ', $entry['relations']))
            . "; source: {$entry['source']}; grant source: {$entry['grantSource']}";
        if ($entry['reserve'] !== null) {
            $line .= "; reserve: {$entry['reserve']}; reserve source: {$entry['reserveSource']}";
        }
        return $line;
    }

    /** @param DirectionEvidence $entry */
    private static function direction(array $entry): string
    {
        $line = "evidence: {$entry['status']}; " . self::directionFields($entry);
        if ($entry['omissions'] !== []) {
            $line .= '; omissions: ' . implode(', ', $entry['omissions']);
        }
        $site = $entry['site'];
        if ($site !== null) {
            $line .= "; site: {$site['declaration']} -> {$site['target']} at {$site['file']}:{$site['line']} ({$site['kind']})";
        }
        return $entry['partialRanking'] ? $line . '; partial ranking' : $line;
    }

    private static function place(string $path, ?int $line): string
    {
        return ($path === '' ? '' : ' ' . $path) . ($line === null ? '' : ':' . $line);
    }

    private static function counts(Report $report): string
    {
        $abstentions = self::dataGaps($report->population);
        $units = [];
        foreach ($report->population->judgedCounts() as $judged) {
            $units[$judged['unit']] = ['judged' => ($units[$judged['unit']]['judged'] ?? 0) + $judged['count'], 'unjudged' => 0];
        }
        foreach ($abstentions as $absence) {
            $units[$absence->unit] = ['judged' => $units[$absence->unit]['judged'] ?? 0, 'unjudged' => ($units[$absence->unit]['unjudged'] ?? 0) + $absence->count];
        }
        ksort($units, \SORT_STRING);
        $counts = [];
        foreach ($units as $unit => $count) {
            if ($count['unjudged'] === 0) {
                continue;
            }
            $counts[] = \sprintf('%s: %d judged, %d not judged', $unit, $count['judged'], $count['unjudged']);
        }
        return 'Rule population incomplete — ' . implode('; ', $counts) . '.';
    }

    private static function group(RuleAbstention $absence): string
    {
        return PublishedUtf8::singleLine(\sprintf('  %s / %s (%s), gate %s: %s — %d %s judgement(s) not judged%s', $absence->producer, $absence->channel->code, $absence->level->value, $absence->gate, $absence->reason, $absence->count, $absence->unit, $absence->examples === [] ? '' : '; examples: ' . implode(', ', $absence->examples)));
    }
}
