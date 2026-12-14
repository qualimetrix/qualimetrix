<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\Debug;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Analysis\Evidence\CodeSmell\CodeSmellLocation;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;

/** Evaluates debug-call smells and their non-output exceptions. */
final class DebugCodeSmells
{
    /**
     * Debug function => whether its second positional parameter is `$return`. Only print_r() and
     * var_export() have one; for var_dump(), dd() and dump() a second argument is one more printed value.
     */
    private const FUNCTIONS = [
        'var_dump' => false,
        'print_r' => true,
        'var_export' => true,
        'dd' => false,
        'dump' => false,
        'debug_print_backtrace' => false,
        'debug_zval_dump' => false,
    ];
    public function location(FuncCall $node, string $subjectId): ?CodeSmellLocation
    {
        $arguments = CaptureInvocation::arguments($node);
        $name = CallTargetName::globalFunction($node);
        if ($name === null || $arguments === null) {
            return null;
        }

        if (!isset(self::FUNCTIONS[$name]) || $this->isReturnMode($arguments, self::FUNCTIONS[$name])) {
            return null;
        }

        return new CodeSmellLocation('debug_code', $node->getStartLine(), $node->getStartTokenPos(), $subjectId, $name);
    }

    /** @param list<Arg|ArgPlaceholder> $arguments a placeholder for a `?` the call fills by name */
    private function isReturnMode(array $arguments, bool $hasPositionalReturn): bool
    {
        foreach ($hasPositionalReturn ? $arguments : [] as $argument) {
            if ($argument instanceof Arg && $argument->name?->toString() === 'return') {
                return $this->isTrue($argument);
            }
        }

        $positional = array_values(array_filter($arguments, static fn(Node $argument): bool => !$argument instanceof Arg || $argument->name === null));

        return $hasPositionalReturn && $this->isTrue($positional[1] ?? null);
    }

    /**
     * A literal `$return` flag PHP reads as true: `true`, or a non-zero number
     * or a string other than '' and '0', which coerce to it (or, under
     * strict_types, throw before anything is printed). A sign keeps a number's
     * truthiness.
     */
    private function isTrue(?Node $argument): bool
    {
        $value = $argument instanceof Arg ? $argument->value : null;
        while ($value instanceof UnaryMinus || $value instanceof UnaryPlus) {
            $value = $value->expr;
        }

        return match (true) {
            $value instanceof ConstFetch => $value->name->toLowerString() === 'true',
            $value instanceof Int_ => $value->value !== 0,
            $value instanceof Float_ => $value->value !== 0.0,
            $value instanceof String_ => $value->value !== '' && $value->value !== '0',
            default => false,
        };
    }
}
