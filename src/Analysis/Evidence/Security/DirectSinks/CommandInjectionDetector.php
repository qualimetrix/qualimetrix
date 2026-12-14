<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Security\DirectSinks;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\ShellExec;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;

/**
 * Detects command injection patterns: a superglobal reaching a command
 * execution function's argument or a backtick command.
 *
 * Which wrappers carry the superglobal's value, and which (`escapeshellarg()`,
 * `escapeshellcmd()`, any other call, `(int)`/`(float)` casts) end the
 * search, is decided by {@see SuperglobalAnalyzer}.
 */
final readonly class CommandInjectionDetector
{
    /** @var list<string> Command execution functions */
    private const COMMAND_FUNCTIONS = [
        'exec',
        'system',
        'passthru',
        'shell_exec',
        'proc_open',
        'popen',
    ];

    public function __construct(
        private SuperglobalAnalyzer $superglobalAnalyzer,
    ) {}

    /**
     * Detect command injection in a function call node.
     *
     * @return list<SecurityPatternLocation>
     */
    public function detectInFuncCall(FuncCall $node): array
    {
        $functionName = CallTargetName::globalFunction($node);

        if (!\in_array($functionName, self::COMMAND_FUNCTIONS, true)) {
            return [];
        }

        // A closure called later receives the arguments a partial application
        // binds now; one called at once receives the supplied ones as well.
        foreach (CaptureInvocation::arguments($node) ?? $node->getRawArgs() as $arg) {
            // An unpacked array literal passes its elements.
            $values = !$arg instanceof Arg ? [] : ($arg->unpack && $arg->value instanceof Array_ ? array_column($arg->value->items, 'value') : [$arg->value]);
            foreach ($values as $value) {
                $varName = $this->superglobalAnalyzer->findSuperglobal($value);
                if ($varName !== null) {
                    return [
                        new SecurityPatternLocation(
                            type: 'command_injection',
                            line: $node->getStartLine(),
                            context: "\${$varName} in {$functionName}() call",
                            superglobal: $varName,
                        ),
                    ];
                }
            }
        }

        return [];
    }

    /**
     * Detect command injection in a backtick command, which PHP runs
     * exactly like `shell_exec()`.
     *
     * @return list<SecurityPatternLocation>
     */
    public function detectInShellExec(ShellExec $node): array
    {
        $varName = $this->superglobalAnalyzer->findSuperglobal(...$node->parts);
        if ($varName === null) {
            return [];
        }

        return [
            new SecurityPatternLocation(
                type: 'command_injection',
                line: $node->getStartLine(),
                context: "\${$varName} in backtick command",
                superglobal: $varName,
            ),
        ];
    }
}
