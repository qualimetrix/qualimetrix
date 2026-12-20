<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement;

use Closure;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CollectionOutput;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileMeasurementCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\SourceMeasuringCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionSourceInterface;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\FileDeclarationIndex;
use SplFileInfo;
use Traversable;

final class CompositeCollector implements FileMeasurementCollectorInterface
{
    /** @var list<MetricCollectorInterface> */
    private readonly array $collectors;

    /** @var list<DerivedCollectorInterface> */
    private readonly array $derivedCollectors;

    private readonly DerivedCollectorRunner $derivedCollectorRunner;

    /** @var array<int, TraitCompositionOwner> */
    private array $compositionOwners = [];

    /**
     * The registrar factory is required, not optional: this constructor is also
     * reached positionally by the parallel worker bootstrap, where a dependency
     * that may be omitted would produce workers that silently number files
     * without a registrar.
     *
     * @param iterable<MetricCollectorInterface> $collectors
     * @param iterable<DerivedCollectorInterface> $derivedCollectors
     */
    public function __construct(
        iterable $collectors,
        private readonly DeclarationRegistrarFactory $declarationRegistrarFactory,
        iterable $derivedCollectors = [],
        private readonly ?DependencyTraversalParticipantInterface $dependencyTraversalParticipant = null,
    ) {
        $this->collectors = $collectors instanceof Traversable
            ? iterator_to_array($collectors, false)
            : array_values($collectors);

        $this->derivedCollectors = $derivedCollectors instanceof Traversable
            ? iterator_to_array($derivedCollectors, false)
            : array_values($derivedCollectors);
        $this->derivedCollectorRunner = new DerivedCollectorRunner(
            $this->derivedCollectors,
        );
    }

    /**
     * Collects metrics and optionally dependencies via single AST traversal.
     *
     * @param Node[] $ast
     * @param RelativePath $filePath Project-relative path for dependency-visitor
     *                               keying. Caller (FileProcessor) computes this once
     *                               so projectRoot threading stays at the boundary.
     */
    public function collect(SplFileInfo $file, array $ast, RelativePath $filePath): CollectionOutput
    {
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);

        if ($this->collectors === [] && $this->dependencyTraversalParticipant === null) {
            return new CollectionOutput($this->withLexicalNamespaces(new MetricBag(), $ast), [], []);
        }

        $traverser = new NodeTraverser();
        $this->configureTraverser($traverser, $filePath);
        $traverser->traverse($ast);

        return new CollectionOutput(
            $this->withLexicalNamespaces($this->collectMetrics($file, $ast, $filePath), $ast),
            $this->dependencyTraversalParticipant?->dependencies() ?? [],
            $this->dependencyTraversalParticipant?->classLikeDeclarations() ?? [],
        );
    }

    public function forDeclarations(Closure $needsCallableBindings): self
    {
        $sources = [];
        foreach ($this->collectors as $collector) {
            if (!$collector instanceof TraitCompositionSourceInterface) {
                continue;
            }
            $key = $collector->owner()->value;
            if (isset($sources[$key])) {
                throw new LogicException("Duplicate trait composition source: $key");
            }
            $sources[$key] = $collector->forComposition();
        }

        $collectors = [new DeclarationBindings($needsCallableBindings)];
        $owners = [];
        foreach (TraitCompositionOwner::cases() as $owner) {
            $owners[\count($collectors)] = $owner;
            $collectors[] = $sources[$owner->value] ?? throw new LogicException("Missing trait composition source: $owner->value");
        }

        $projection = new self(
            $collectors,
            $this->declarationRegistrarFactory,
            dependencyTraversalParticipant: $this->dependencyTraversalParticipant ?? throw new LogicException('Declaration collection requires dependency traversal'),
        );
        $projection->compositionOwners = $owners;

        return $projection;
    }

    /**
     * Resets all collectors between files.
     */
    public function reset(): void
    {
        foreach ($this->collectors as $collector) {
            $collector->reset();
        }
    }

    public function measureSource(string $source): void
    {
        foreach ($this->collectors as $collector) {
            if ($collector instanceof SourceMeasuringCollectorInterface) {
                $collector->measureSource($source);
            }
        }
    }

    /**
     * @return list<MetricCollectorInterface>
     */
    public function getCollectors(): array
    {
        return $this->collectors;
    }

    /**
     * @return list<DerivedCollectorInterface>
     */
    public function getDerivedCollectors(): array
    {
        return $this->derivedCollectors;
    }

    /**
     * The registrar registers the whole file in its own walk from
     * `beforeTraverse()`, so every rank is final before any producer asks.
     * It goes in first so that walk also precedes every other visitor's
     * `beforeTraverse()`.
     */
    private function configureTraverser(NodeTraverser $traverser, RelativePath $filePath): void
    {
        $registrar = $this->declarationRegistrarFactory->createForFile();
        $traverser->addVisitor($registrar);
        $index = $registrar->index();

        foreach ($this->collectors as $collector) {
            $visitor = $collector->getVisitor();
            self::deliverDeclarationIndex($collector, $index);
            if ($visitor !== $collector) {
                self::deliverDeclarationIndex($visitor, $index);
            }
            $traverser->addVisitor($visitor);
        }

        if ($this->dependencyTraversalParticipant !== null) {
            $this->dependencyTraversalParticipant->beginFile($filePath, $index);
            $traverser->addVisitor($this->dependencyTraversalParticipant);
        }
    }

    private static function deliverDeclarationIndex(object $participant, FileDeclarationIndex $index): void
    {
        if ($participant instanceof DeclarationIndexAwareInterface) {
            $participant->useDeclarationIndex($index);
        }
    }

    /** @param Node[] $ast */
    private function collectMetrics(SplFileInfo $file, array $ast, RelativePath $filePath): MetricBag
    {
        $result = new MetricBag();
        foreach ($this->collectors as $position => $collector) {
            if ($collector instanceof DeclarationBindings) {
                foreach ($collector->callableNamespaces() as $namespace) {
                    $result = $result->withEntry(FileNamespaceIndex::CALLABLE_NAMESPACE_ENTRY, ['namespace' => $namespace]);
                }
                continue;
            }
            $result = $result->merge($collector->collect($file, $ast));
            if (isset($this->compositionOwners[$position])) {
                $result = $result->withEntry(TraitCompositionOwner::FILE_COMPLETION, [
                    'owner' => $this->compositionOwners[$position]->value,
                    'file' => $filePath->value(),
                ]);
            }
        }

        if ($this->derivedCollectors === []) {
            return $result;
        }
        return $this->derivedCollectorRunner->apply($result, $this->collectors, $filePath);
    }

    /** @param Node[] $ast */
    private function withLexicalNamespaces(MetricBag $bag, array $ast): MetricBag
    {
        $seen = [];
        foreach ($ast as $node) {
            if (!$node instanceof Node\Stmt\Namespace_) {
                continue;
            }
            $namespace = $node->name?->toString() ?? '';
            if (isset($seen[$namespace])) {
                continue;
            }
            $seen[$namespace] = true;
            $bag = $bag->withEntry(FileNamespaceIndex::LEXICAL_NAMESPACE_ENTRY, ['namespace' => $namespace]);
        }

        return $bag;
    }

}
