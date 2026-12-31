<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Prose;

use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\Population\RuleAbstention;
use Qualimetrix\Reporting\Contract\Report\Report;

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
        $lines = [\sprintf('Policy (source: %s): required: %d, evaluated: %d, skipped: %d, unjudged: %d', implode(', ', $policy->sources), $policy->required, $policy->evaluated, $policy->skipped, $policy->unjudged)];
        foreach ($policy->answers as $answer) {
            $item = $answer['obligation'];
            $prefix = ($item->local ? 'Local ' : '') . $item->describe();
            if (($answer['outside'] ?? 0) > 0) {
                $lines[] = "  $prefix — outside selection: {$answer['outside']}";
            }
            foreach ($answer['reasons'] as $reason) {
                $lines[] = "  $prefix — {$answer['state']}: $reason";
            }
            foreach ($answer['breaches'] as $breach) {
                $place = self::place($breach['path'], $breach['line']);
                $lines[] = "  $prefix — {$breach['reference']}$place: {$breach['message']}";
            }
            self::appendEvidence($lines, $prefix, $answer['evidence'] ?? []);
        }
        return array_map(static fn(string $line): string => preg_replace_callback(
            '/[\x00-\x1f\x7f]/',
            static fn(array $match): string => rawurlencode($match[0]),
            $line,
        ) ?? $line, $lines);
    }

    /**
     * @param list<string> $lines
     * @param list<array{view:string, root:string, file:string, reason:string, source:string, status:string}> $evidence
     */
    private static function appendEvidence(array &$lines, string $prefix, array $evidence): void
    {
        foreach ($evidence as $entry) {
            $line = "  $prefix — evidence: {$entry['status']}; view: {$entry['view']}; root: {$entry['root']}; file: {$entry['file']}; reason: {$entry['reason']}; source: {$entry['source']}";
            $lines[] = preg_replace_callback(
                '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{FFFE}\x{FFFF}]/u',
                static fn(array $match): string => rawurlencode($match[0]),
                $line,
            ) ?? rawurlencode($line);
        }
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
        return \sprintf('  %s / %s (%s), gate %s: %s — %d %s judgement(s) not judged%s', $absence->producer, $absence->channel->code, $absence->level->value, $absence->gate, $absence->reason, $absence->count, $absence->unit, $absence->examples === [] ? '' : '; examples: ' . implode(', ', $absence->examples));
    }
}
