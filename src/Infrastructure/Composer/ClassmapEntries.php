<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

/** One traversal in source order. Unusable items still cost work, but never shadow a readable entry. */
final class ClassmapEntries extends NodeVisitorAbstract
{
    /** @var array<string, string> */
    private array $entries = [];

    /** @param array<string, string> $variables */
    public function __construct(
        private readonly ClassmapPath $path,
        private readonly array $variables,
        private readonly ?InstallBudget $budget,
    ) {}

    /**
     * @param array<Node\Stmt> $statements
     *
     * @return array<string, string>
     */
    public function collect(array $statements): array
    {
        $this->entries = [];
        (new NodeTraverser($this))->traverse($statements);

        return $this->entries;
    }

    public function enterNode(Node $node): null
    {
        if (!$node instanceof Node\ArrayItem) {
            return null;
        }
        $this->budget?->require(1, 0);
        if (!$node->key instanceof Node\Scalar\String_) {
            return null;
        }
        $key = $node->key->value;
        $this->budget?->require(0, \strlen($key));
        $path = $this->path->resolve($node->value, $this->variables, $this->budget);
        if ($path !== null && !isset($this->entries[$key])) {
            $this->budget?->require(1, \strlen($path));
            $this->entries[$key] = $path;
        }

        return null;
    }
}
