<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ErrorSuppress;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Analysis\Evidence\CodeSmell\BooleanArgument\BooleanArgumentSmells;
use Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow\ChainOfAttempts;
use Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow\ControlFlowSmells;
use Qualimetrix\Analysis\Evidence\CodeSmell\Debug\DebugCodeSmells;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ResettableVisitorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\VisitorMethodTrackingTrait;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\SuperglobalRead;

/** Traverses AST nodes and delegates code-smell semantics to subject companions. */
final class CodeSmellVisitor extends NodeVisitorAbstract implements DeclarationIndexAwareInterface, ResettableVisitorInterface
{
    use VisitorMethodTrackingTrait;

    /** @var list<CodeSmellLocation> */
    private array $locations = [];

    /** @var array<int, true> Object ids of the tries that form a foreach chain of attempts */
    private array $chainAttempts = [];

    public function __construct(
        private readonly ControlFlowSmells $controlFlowSmells = new ControlFlowSmells(),
        private readonly DebugCodeSmells $debugCodeSmells = new DebugCodeSmells(),
        private readonly BooleanArgumentSmells $booleanArgumentSmells = new BooleanArgumentSmells(),
        private readonly ChainOfAttempts $chainOfAttempts = new ChainOfAttempts(),
    ) {}

    public function reset(): void
    {
        $this->locations = [];
        $this->chainAttempts = [];
        $this->resetVisitorMethodContext();
    }

    public function enterNode(Node $node): ?int
    {
        $this->enterVisitorMethodContext($node);
        if ($node instanceof Foreach_) {
            foreach ($this->chainOfAttempts->attempts($node) as $attempt) {
                $this->chainAttempts[spl_object_id($attempt)] = true;
            }
        }

        $subjectId = $this->currentFileEntrySubjectId();
        $this->append($this->controlFlowSmells->locations($node, $subjectId, isset($this->chainAttempts[spl_object_id($node)])));
        if ($node instanceof FuncCall) {
            $location = $this->debugCodeSmells->location($node, $subjectId);
            if ($location !== null) {
                $this->append([$location]);
            }
        }
        if ($node instanceof ClassMethod || $node instanceof Function_ || $node instanceof Closure || $node instanceof ArrowFunction) {
            $this->append($this->booleanArgumentSmells->locations($node, $subjectId));
        }
        $this->recordResidual($node, $subjectId);

        return null;
    }

    public function leaveNode(Node $node): null
    {
        $this->leaveVisitorMethodContext($node);

        return null;
    }

    /** @return list<CodeSmellLocation> */
    public function getLocations(): array
    {
        return $this->locations;
    }

    /** @return list<CodeSmellLocation> */
    public function getLocationsByType(string $type): array
    {
        return array_values(array_filter($this->locations, static fn(CodeSmellLocation $location): bool => $location->type === $type));
    }

    public function getCountByType(string $type): int
    {
        return \count($this->getLocationsByType($type));
    }

    /** @return array<string, int|string> */
    public function getSubjectComponents(CodeSmellLocation $location): array
    {
        return $this->fileEntrySubjectComponents($location->subjectId);
    }

    /**
     * The function an `@` silences when it is one call, fully qualified and lower-case: written
     * directly, or every capture the pipe or an immediate call runs naming the same one.
     */
    private function suppressedFunction(Node $expr): ?string
    {
        $calls = CaptureMarking::consumed($expr);
        $names = array_unique(array_map(
            static fn(Node $call): ?string => $call instanceof FuncCall ? CallTargetName::globalFunction($call) ?? CallTargetName::qualifiedFunction($call) : null,
            $calls === [] ? [$expr] : $calls,
        ));

        return \count($names) === 1 ? $names[array_key_first($names)] : null;
    }

    /** @param list<CodeSmellLocation> $locations */
    private function append(array $locations): void
    {
        array_push($this->locations, ...$locations);
    }

    private function recordResidual(Node $node, string $subjectId): void
    {
        if ($node instanceof Eval_) {
            $this->append([new CodeSmellLocation('eval', $node->getStartLine(), $node->getStartTokenPos(), $subjectId)]);
        } elseif ($node instanceof ErrorSuppress) {
            $name = $this->suppressedFunction($node->expr);
            $this->append([new CodeSmellLocation('error_suppression', $node->getStartLine(), $node->getStartTokenPos(), $subjectId, $name)]);
        } elseif ($node instanceof Variable && ($name = SuperglobalRead::ofVariable($node)) !== null) {
            $this->append([new CodeSmellLocation('superglobals', $node->getStartLine(), $node->getStartTokenPos(), $subjectId, $name)]);
        }
    }
}
