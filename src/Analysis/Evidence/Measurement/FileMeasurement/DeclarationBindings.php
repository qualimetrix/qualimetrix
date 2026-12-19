<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement;

use Closure;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceMetricProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\SourceMeasuringCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\VisitorCallableScope;
use Qualimetrix\Analysis\Evidence\Measurement\Visitor\VisitorMethodContext;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\FileDeclarationIndex;
use SplFileInfo;

/** Namespace membership for every file and exact local bindings for source controls. */
final class DeclarationBindings extends NodeVisitorAbstract implements MetricCollectorInterface, SourceMeasuringCollectorInterface, CallableMetricsProviderInterface, NamespaceMetricProviderInterface, DeclarationIndexAwareInterface
{
    private ?VisitorMethodContext $context = null;
    private string $namespace = '';

    /** @var list<VisitorCallableScope> */
    private array $scopes = [];

    /** @var array<string, int> */
    private array $blocks = [];

    /** @var array<string, true> */
    private array $declared = [];

    /** @param Closure(string): bool $needsCallableBindings */
    public function __construct(private readonly Closure $needsCallableBindings) {}

    public function reset(): void
    {
        $this->context = null;
        $this->namespace = '';
        $this->scopes = $this->blocks = $this->declared = [];
    }

    public function measureSource(string $source): void
    {
        if (($this->needsCallableBindings)($source)) {
            $this->context = new VisitorMethodContext();
        }
    }

    public function useDeclarationIndex(FileDeclarationIndex $index): void
    {
        $this->context?->useDeclarationIndex($index);
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = $node->name?->toString() ?? '';
            $this->blocks[$this->namespace] ??= $node->getStartLine();
        }
        if ($node instanceof Node\FunctionLike) {
            $this->declared[$this->namespace] = true;
        }
        $scope = $this->context?->enter($node);
        if ($scope !== null) {
            $this->scopes[] = $scope;
        }

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        $this->context?->leave($node);
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = '';
        }

        return null;
    }

    public function getCallablesWithMetrics(RelativePath $file): array
    {
        $callables = [];
        if ($this->context !== null) {
            foreach ($this->scopes as $scope) {
                $callables[] = $this->context->createCallableWithMetrics($scope, $file, new MetricBag());
            }
        }

        return $callables;
    }

    public function getNamespacesWithMetrics(): array
    {
        $namespaces = [];
        foreach ($this->blocks === [] ? ['' => 1] : $this->blocks as $namespace => $line) {
            $namespaces[] = new NamespaceWithMetrics($namespace, $line, new MetricBag());
        }

        return $namespaces;
    }

    public function collect(SplFileInfo $file, array $ast): MetricBag
    {
        return new MetricBag();
    }

    /** @return list<string> */
    public function callableNamespaces(): array
    {
        return array_keys($this->declared);
    }

    public function getVisitor(): NodeVisitorAbstract
    {
        return $this;
    }

    public function getName(): string
    {
        return 'declaration-bindings';
    }

    public function provides(): array
    {
        return [];
    }

    public function getMetricDefinitions(): array
    {
        return [];
    }
}
