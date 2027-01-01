<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;

/** One independent allowance shared across views, including any conflict binding. */
final class RootWork
{
    public readonly AssignmentWork $assignment;

    public function __construct(int $entries = 4_000_000, int $bytes = 134_217_728, private int $reportBytes = 8_388_608)
    {
        $this->assignment = AssignmentWork::forPlacement($entries, $bytes);
    }

    public function report(string ...$parts): void
    {
        $bytes = 512;
        foreach ($parts as $part) {
            $bytes += 6 * \strlen($part);
        }
        $this->assignment->reserve(1, upcoming: $bytes);
        if (($this->reportBytes -= $bytes) < 0) {
            throw new AssignmentLimit();
        }
    }
}
