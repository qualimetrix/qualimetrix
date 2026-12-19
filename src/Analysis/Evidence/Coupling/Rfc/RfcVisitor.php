<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ResettableVisitorInterface;

/** Collects independent raw RFC facts for each named physical declaration. */
final class RfcVisitor extends NodeVisitorAbstract implements ResettableVisitorInterface
{
    /** @var array<int, RfcClassFacts> */
    private array $classes = [];

    private string $namespace = '';

    private bool $compositionOnly = false;
    private int $anonymousDepth = 0;

    public static function forComposition(): self
    {
        $visitor = new self();
        $visitor->compositionOnly = true;

        return $visitor;
    }

    public function reset(): void
    {
        $this->classes = [];
        $this->anonymousDepth = 0;
        $this->namespace = '';
    }

    /** @return array<int, RfcClassFacts> */
    public function getClassesData(): array
    {
        return $this->classes;
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = $node->name?->toString() ?? '';
        } elseif ($node instanceof Node\Stmt\ClassLike) {
            if ($node->name === null) {
                ++$this->anonymousDepth;
            } else {
                $this->classes[$node->getStartFilePos()] = $this->compositionOnly
                    ? RfcClassFacts::forComposition($node, $this->namespace, $this->anonymousDepth)
                    : RfcClassFacts::fromNode($node, $this->namespace);
            }
        }

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = '';
        } elseif ($node instanceof Node\Stmt\ClassLike && $node->name === null) {
            --$this->anonymousDepth;
        }

        return null;
    }
}
