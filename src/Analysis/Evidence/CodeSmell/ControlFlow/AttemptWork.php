<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Core\Ast\CaptureInvocation;

/** Recognizes work evaluated before a chain-of-attempts exit. */
final class AttemptWork
{
    public function in(Expr $expression): bool
    {
        return $this->inNode($expression);
    }

    public function inNode(Node $node): bool
    {
        $visitor = new class extends NodeVisitorAbstract {
            public bool $found = false;

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof FunctionLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if (!$this->isExecutedWork($node)) {
                    return null;
                }

                $this->found = true;

                return NodeVisitor::STOP_TRAVERSAL;
            }

            private function isExecutedWork(Node $node): bool
            {
                if ($node instanceof FuncCall || $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
                    return CaptureInvocation::invokes($node);
                }

                return $node instanceof New_
                    || $node instanceof Pipe
                    || $node instanceof Include_
                    || $node instanceof Throw_
                    || $node instanceof ShellExec
                    || $node instanceof Eval_;
            }
        };

        (new NodeTraverser($visitor))->traverse([$node]);

        return $visitor->found;
    }
}
