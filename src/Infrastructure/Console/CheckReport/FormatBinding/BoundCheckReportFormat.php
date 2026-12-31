<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\CheckReport\FormatBinding;

use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Report\Report;

final readonly class BoundCheckReportFormat
{
    private const int LISTED = 20;

    public function __construct(public FormatterInterface $formatter, public FormatterContext $context) {}

    /** @return list<string> */
    public function incompletePolicy(Report $report): array
    {
        if (\in_array($this->formatter->getName(), ['text', 'summary', 'health', 'json'], true)) {
            return [];
        }
        $policy = $report->population->policy;
        if ($policy === null) {
            return ['Strict policy incomplete: no policy evidence was recorded.'];
        }
        $lines = [\sprintf(
            'Strict policy incomplete: required: %d, evaluated: %d, skipped: %d, unjudged: %d',
            $policy->required,
            $policy->evaluated,
            $policy->skipped,
            $policy->unjudged,
        )];
        foreach ($policy->answers as $answer) {
            if ($answer['obligation']->local || $answer['state'] === 'evaluated') {
                continue;
            }
            if (\count($lines) > self::LISTED) {
                $lines[] = '  See --format=json for all policy obligations.';
                break;
            }
            $lines[] = self::printable(\sprintf(
                '  %s (%s): %s',
                $answer['obligation']->describe(),
                $answer['state'],
                implode('; ', $answer['reasons']),
            ));
        }
        return $lines;
    }

    /** Keep configured names and reasons on one CI log line. */
    private static function printable(string $line): string
    {
        $encode = static fn(array $match): string => rawurlencode($match[0]);

        return preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{FFFE}\x{FFFF}]/u', $encode, $line)
            ?? preg_replace_callback('/[^\x20-\x7E]/', $encode, $line)
            ?? rawurlencode($line);
    }
}
