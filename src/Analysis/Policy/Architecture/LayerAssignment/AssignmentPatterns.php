<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed;

/** PCRE also emits a warning containing private pattern text before the owner reports failure. */
final class AssignmentPatterns
{
    /**
     * @template T
     *
     * @param Closure():T $operation
     *
     * @return T|null
     */
    public static function evaluate(Closure $operation): mixed
    {
        $previous = null;
        $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous): bool {
            if (str_starts_with($message, 'preg_match():') && \in_array($file, [
                \dirname(__DIR__) . '/Layer/CapturePattern.php',
                \dirname(__DIR__) . '/Allow/LayerSelector.php',
            ], true)) {
                return true;
            }

            return $previous !== null && $previous($level, $message, $file, $line) !== false;
        }, \E_WARNING);
        try {
            return $operation();
        } catch (AssignmentLimit|PatternEvaluationFailed) {
            return null;
        } finally {
            restore_error_handler();
        }
    }
}
