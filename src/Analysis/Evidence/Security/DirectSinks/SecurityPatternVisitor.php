<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Security\DirectSinks;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ResettableVisitorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\VisitorMethodTrackingTrait;
use Qualimetrix\Core\Ast\CaptureMarking;

/**
 * AST visitor that detects security patterns: SQL injection, XSS, command injection.
 *
 * Thin dispatcher that delegates detection to focused detectors:
 * - {@see SqlInjectionDetector} — SQL injection via concatenation, interpolation, SQL functions
 * - {@see XssDetector} — XSS via echo/print of unsanitized superglobals
 * - {@see CommandInjectionDetector} — command injection via exec/system/etc. and backticks
 *
 * Shared superglobal analysis logic lives in {@see SuperglobalAnalyzer}.
 *
 * One SQL injection finding is reported per query: a query nested in a
 * reported one is reported again only for a superglobal read the enclosing
 * query did not reach, such as a subquery built inside a call.
 */
final class SecurityPatternVisitor extends NodeVisitorAbstract implements DeclarationIndexAwareInterface, ResettableVisitorInterface
{
    use VisitorMethodTrackingTrait;

    /** @var list<SecurityPatternLocation> */
    private array $locations = [];

    /**
     * Object ids of the superglobal reads a reported query reached. A
     * superglobal search looks through concatenation and interpolation, so a
     * query nested in a reported one reaches the same reads again.
     *
     * @var array<int, true>
     */
    private array $reportedReads = [];

    private readonly SqlInjectionDetector $sqlInjectionDetector;
    private readonly XssDetector $xssDetector;
    private readonly CommandInjectionDetector $commandInjectionDetector;

    public function __construct()
    {
        $superglobalAnalyzer = new SuperglobalAnalyzer();
        $this->sqlInjectionDetector = new SqlInjectionDetector($superglobalAnalyzer);
        $this->xssDetector = new XssDetector($superglobalAnalyzer);
        $this->commandInjectionDetector = new CommandInjectionDetector($superglobalAnalyzer);
    }

    public function reset(): void
    {
        $this->locations = [];
        $this->reportedReads = [];
        $this->resetVisitorMethodContext();
    }

    public function enterNode(Node $node): ?int
    {
        $this->enterVisitorMethodContext($node);
        // The piped value is entered before the capture it reaches, so the
        // sink reports first and a query built in the piped value is
        // anchored where the direct call would anchor it.
        // Every branch a conditional consumer may call shares the piped value's
        // reads; each sink judges them as they stood before the pipe.
        $before = $this->reportedReads;
        foreach ($node instanceof Pipe ? CaptureMarking::consumed($node) : [] as $sink) {
            $this->detectSqlInjection($sink, $before);
        }
        $this->detectSqlInjection($node);
        $this->addLocations(match (true) {
            $node instanceof Node\Stmt\Echo_ => $this->xssDetector->detectInEcho($node),
            $node instanceof Print_ => $this->xssDetector->detectInPrint($node),
            $node instanceof FuncCall => $this->commandInjectionDetector->detectInFuncCall($node),
            $node instanceof ShellExec => $this->commandInjectionDetector->detectInShellExec($node),
            default => [],
        });

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        $this->leaveVisitorMethodContext($node);

        return null;
    }

    /**
     * @return list<SecurityPatternLocation>
     */
    public function getLocations(): array
    {
        return $this->locations;
    }

    /**
     * @return list<SecurityPatternLocation>
     */
    public function getLocationsByType(string $type): array
    {
        return array_values(
            array_filter(
                $this->locations,
                static fn(SecurityPatternLocation $loc): bool => $loc->type === $type,
            ),
        );
    }

    /** @param array<int, true>|null $reported the reads already reported; null for the current ones */
    private function detectSqlInjection(Node $node, ?array $reported = null): void
    {
        $locations = $this->sqlInjectionDetector->detect($node, $reported ?? $this->reportedReads);
        if ($locations === []) {
            return;
        }

        foreach ($this->sqlInjectionDetector->reads($node) as $read) {
            $this->reportedReads[spl_object_id($read->node)] = true;
        }

        $this->addLocations($locations);
    }

    /**
     * @param list<SecurityPatternLocation> $locations
     */
    private function addLocations(array $locations): void
    {
        foreach ($locations as $location) {
            $this->locations[] = new SecurityPatternLocation(
                type: $location->type,
                line: $location->line,
                context: $location->context,
                subjectId: $this->currentFileEntrySubjectId(),
                superglobal: $location->superglobal,
            );
        }
    }

    /** @return array<string, int|string> */
    public function getSubjectComponents(SecurityPatternLocation $location): array
    {
        if ($location->subjectId === null) {
            throw new LogicException('Security pattern location is missing its subject reference');
        }

        return $this->fileEntrySubjectComponents($location->subjectId);
    }
}
