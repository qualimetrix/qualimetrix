<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\AssignmentMismatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed;

/** PCRE also emits a warning containing private pattern text before the owner reports failure. */
final class AssignmentPatterns
{
    /** @param Closure():?DetachedAssignments $operation */
    public static function evaluate(Closure $operation): ?DetachedAssignments
    {
        $previous = null;
        $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous): bool {
            if (str_starts_with($message, 'preg_match():') && $file === \dirname(__DIR__) . '/Layer/CapturePattern.php') {
                return true;
            }

            return $previous !== null && $previous($level, $message, $file, $line) !== false;
        }, \E_WARNING);
        try {
            return $operation();
        } catch (AssignmentLimit|AssignmentMismatch|PatternEvaluationFailed) {
            return null;
        } finally {
            restore_error_handler();
        }
    }
}
