<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;

/** One independent allowance shared across views, including any conflict binding. */
final class RootWork
{
    public const string REFUSAL = 'Required root answers and exceptions exceed the policy report budget.';
    public const int MANDATORY_BYTES = 4_194_304;
    // At most six bytes per input byte for JSON escapes, three for percent encoding.
    public const int ESCAPED = 6;

    public readonly AssignmentWork $assignment;
    private int $reserved = 0;

    public function __construct(int $entries = 4_000_000, int $bytes = 134_217_728, private int $reportBytes = 8_388_608)
    {
        $this->assignment = AssignmentWork::forPlacement($entries, $bytes);
    }

    public static function charge(int &$remaining, int $cost, ResolvedValueInterface $section): void
    {
        if (($remaining -= $cost) < 0) {
            $section->refuse(self::REFUSAL);
        }
    }

    public function report(string ...$parts): void
    {
        // Reasons appear only in policy. A breach also appears in violations,
        // grouped violations and top issues, each publishing the view separately.
        $breach = \count($parts) > 1;
        $bytes = $breach ? 4096 : 512;
        foreach ($parts as $part) {
            $bytes += self::ESCAPED * ($breach ? 4 : 1) * \strlen($part);
        }
        if ($breach) {
            // The first fragment is the full label, an upper bound on the view.
            $bytes += self::ESCAPED * 3 * \strlen($parts[0]);
        }
        if (($this->reportBytes -= $bytes) < 0) {
            throw new AssignmentLimit(self::REFUSAL);
        }
        // Allow both the retained report and its serialized copy at publication.
        $this->reserved += $bytes;
        $this->assignment->reserve(1, upcoming: 2 * $this->reserved);
    }
}
