<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingPublication;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Reporting\Publication\Structured\PublishedNumber;

/**
 * Renders the "accepted at 25, now 31" fragment a measured breach carries
 * — what makes a breach distinguishable
 * from a fresh finding without running `explain`.
 *
 * Shared by every formatter that decided to carry the accepted level in its
 * output (see `src/Reporting/README.md`), so the wording stays identical
 * across `text`, `checkstyle`, `gitlab`, `github` and `sarif`.
 */
final class AcceptedLevelNarrator
{
    /**
     * Returns the accepted-level fragment, distinguishing a measured breach
     * from an entry whose comparison the run could not complete.
     */
    public static function describe(Finding $finding): ?string
    {
        if ($finding->baselineVerdict === 'no-entry') {
            return 'not in the baseline';
        }
        if ($finding->baselineVerdict === 'not-compared') {
            return 'not compared: ' . $finding->uncomparedReason;
        }
        $accepted = $finding->acceptedLevel;
        if ($finding->baselineVerdict !== 'worsened' || $accepted === null) {
            return null;
        }

        $current = $accepted->shape() === ChannelShape::Occurrence
            ? $accepted->currentCount
            : self::formatCurrent(PublishedNumber::finite($finding->metricValue));

        return 'worsened: accepted at ' . $accepted->describe() . ($current === null ? '' : ', now ' . $current);
    }

    /**
     * Same trailing-zero trim as {@see \Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel::describe()}
     * applies to the accepted side, so "40.0" and "40" don't print differently
     * depending on which side of "now" they land on.
     */
    private static function formatCurrent(int|float|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (\is_int($value)) {
            return (string) $value;
        }

        $formatted = rtrim(rtrim(\sprintf('%.6F', $value), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }
}
