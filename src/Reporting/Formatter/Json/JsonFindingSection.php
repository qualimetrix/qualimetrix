<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Json;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\FindingPublication\FindingRecord;
use Qualimetrix\Reporting\FindingPublication\PublishedFinding;

final class JsonFindingSection
{
    public function __construct(private readonly FindingRecord $record) {}

    /**
     * @param list<Finding> $findings
     *
     * @return array{errorCount: int, warningCount: int, infoCount: int}
     */
    public function countBySeverity(array $findings): array
    {
        $counts = ['errorCount' => 0, 'warningCount' => 0, 'infoCount' => 0];
        foreach ($findings as $finding) {
            match ($finding->severity) {
                Severity::Error => ++$counts['errorCount'],
                Severity::Warning => ++$counts['warningCount'],
                Severity::Info => ++$counts['infoCount'],
            };
        }

        return $counts;
    }

    /**
     * Formats an array of findings for JSON output.
     *
     * @param list<Finding> $findings
     *
     * @return list<array<string, mixed>>
     */
    public function format(array $findings, FormatterContext $context, FileNamespaceIndex $fileNamespaces): array
    {
        return array_map(
            fn(Finding $v): array => $this->formatFinding($v, $context, $fileNamespaces),
            $findings,
        );
    }

    /**
     * Sorts findings by their stable identity projection.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public function sort(array $findings): array
    {
        usort($findings, static fn(Finding $a, Finding $b): int => self::identitySortKey($a) <=> self::identitySortKey($b));

        return $findings;
    }

    /**
     * Counts findings grouped by rule name.
     *
     * @param list<Finding> $findings
     *
     * @return array<string, int>
     */
    public function countByRule(array $findings): array
    {
        $counts = [];

        foreach ($findings as $finding) {
            $rule = $finding->ruleName;
            $counts[$rule] = ($counts[$rule] ?? 0) + 1;
        }

        arsort($counts);

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    public function formatFinding(Finding $finding, FormatterContext $context, FileNamespaceIndex $fileNamespaces): array
    {
        return $this->record->of($finding, $context, $fileNamespaces);
    }

    /**
     * @return array{string, string, string, int, string, string}
     */
    private static function identitySortKey(Finding $finding): array
    {
        $edge = PublishedFinding::edge($finding);

        return [
            $finding->channel()->code,
            $finding->subject->toCanonical(),
            $finding->occurrenceKey === null ? '' : $finding->occurrenceKey->value,
            $edge === null ? 0 : 1,
            $edge['type'] ?? '',
            $edge['target'] ?? '',
        ];
    }
}
