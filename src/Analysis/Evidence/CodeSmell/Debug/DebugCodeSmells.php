<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\Debug;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Qualimetrix\Analysis\Evidence\CodeSmell\CodeSmellLocation;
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
        if (!$node->name instanceof Name || $arguments === null) {
            return null;
        }

        $name = $node->name->toLowerString();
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

    private function isTrue(?Node $argument): bool
    {
        $value = $argument instanceof Arg ? $argument->value : null;

        return $value instanceof ConstFetch && $value->name->toLowerString() === 'true';
    }
}
