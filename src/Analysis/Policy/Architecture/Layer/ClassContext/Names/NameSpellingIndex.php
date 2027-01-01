<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Canonical observed spelling for each PHP class-name identity in one run.
 *
 * @phpstan-type Maps array{array<string,string>, array<string,string>}
 */
final readonly class NameSpellingIndex
{
    /** @var array<string, string> folded identity => spelling */
    public array $spellings;

    /** @var array<string, string> folded namespace/class prefix => spelling */
    public array $prefixSpellings;

    /**
     * @param iterable<SymbolPath> $analysedClasses
     * @param Maps|null $maps Only for an identical isolated declaration projection.
     */
    public function __construct(DependencyFactsInterface $graph, iterable $analysedClasses, private ?AssignmentWork $work = null, ?array $maps = null)
    {
        if ($maps !== null) {
            [$this->spellings, $this->prefixSpellings] = $maps;
            return;
        }
        $spellings = $this->canonicalSpellings($this->collectSpellings($graph, $analysedClasses));
        $this->spellings = $spellings;
        $this->prefixSpellings = $this->canonicalSpellings($this->collectPrefixes($spellings));
    }

    /**
     * @param iterable<SymbolPath> $analysedClasses
     *
     * @return array<string, array<string, true>>
     */
    private function collectSpellings(DependencyFactsInterface $graph, iterable $analysedClasses): array
    {
        $byIdentity = [];
        foreach ($analysedClasses as $class) {
            $this->add($byIdentity, AnalysedDeclarations::fqnFor($class));
        }
        foreach ($graph->getClassLikeDeclarations() as $declaration) {
            $this->add($byIdentity, AnalysedDeclarations::fqnFor($declaration->logical->symbolPath));
        }
        // The ordinary inventory includes both ends of every ordinary occurrence,
        // including PHPDoc. Only declaration-only edges can add further spellings.
        foreach ($graph->getOrdinaryClasses() as $class) {
            $this->add($byIdentity, AnalysedDeclarations::fqnFor($class));
        }
        foreach ($graph->getDeclarationDependencies() as $dependency) {
            $this->add($byIdentity, AnalysedDeclarations::fqnFor($dependency->sourceLogical()));
            $this->add($byIdentity, AnalysedDeclarations::fqnFor($dependency->targetLogical()));
        }

        return $byIdentity;
    }

    /**
     * @param array<string, string> $spellings
     *
     * @return array<string, array<string, true>>
     */
    private function collectPrefixes(array $spellings): array
    {
        $prefixes = [];
        foreach ($spellings as $spelling) {
            $this->work?->prefixes($spelling);
            $offset = 0;
            while (($end = strpos($spelling, '\\', $offset)) !== false) {
                $this->add($prefixes, substr($spelling, 0, $end));
                $offset = $end + 1;
            }
            $this->add($prefixes, $spelling);
        }

        return $prefixes;
    }

    /**
     * @param array<string, array<string, true>> $formsByIdentity
     *
     * @return array<string, string>
     */
    private function canonicalSpellings(array $formsByIdentity): array
    {
        $spellings = [];
        foreach ($formsByIdentity as $identity => $forms) {
            $this->work?->checkMemory(80 * \count($spellings) + 64 * \count($forms));
            $spellings[$identity] = ClassNameSpelling::canonical(array_keys($forms));
        }

        return $spellings;
    }

    /** @return list<string> Winning spellings in first identity encounter order. */
    public function observedNames(): array
    {
        $this->work?->checkMemory(32 * \count($this->spellings));

        return array_values($this->spellings);
    }

    /**
     * Visit exact endpoints, then the metric walk, then remaining observed spellings.
     * Deduplicate before building escaped cache keys, without folding case.
     *
     * @param iterable<SymbolPath> $metricClasses
     *
     * @return iterable<SymbolPath>
     */
    public function assignmentPaths(DependencyFactsInterface $graph, iterable $metricClasses, AnalysedDeclarations $analysed): iterable
    {
        $seen = [];
        foreach ($graph->getAllDependencies() as $dependency) {
            foreach ([$dependency->sourceLogical(), $dependency->targetLogical()] as $path) {
                if (!isset($seen[$path->namespace][$path->type])) {
                    $this->remember($seen, $path);
                    yield $path;
                }
            }
        }
        foreach ($metricClasses as $path) {
            $this->requireMetricClass($path, $analysed);
            if (!isset($seen[$path->namespace][$path->type])) {
                $this->remember($seen, $path);
                yield $path;
            }
        }
        foreach ($this->spellings as $name) {
            $this->work?->bytes(\strlen($name), 2);
            $path = SymbolPath::fromClassFqn($name);
            if (!isset($seen[$path->namespace][$path->type])) {
                yield $path;
            }
        }
    }

    /** @param array<array-key,array<array-key,true>> $seen */
    private function remember(array &$seen, SymbolPath $path): void
    {
        $this->reserveSpelling($seen, $path->namespace);
        $seen[$path->namespace][$path->type] = true;
    }

    /** @return iterable<string> */
    public function observedKeys(): iterable
    {
        foreach ($this->spellings as $name) {
            $this->work?->observedKey($name);
            yield SymbolPath::fromClassFqn($name)->toCanonical();
        }
    }

    private function requireMetricClass(SymbolPath $path, AnalysedDeclarations $analysed): void
    {
        $name = AnalysedDeclarations::fqnFor($path);
        if ($name !== null && $this->spellingOf($name) === $name && $analysed->explicitlyContains($name)) {
            $expected = SymbolPath::fromClassFqn($name);
            if ([$path->getType(), $path->namespace, $path->type] === [$expected->getType(), $expected->namespace, $expected->type]) {
                return;
            }
        }
        if ($this->work !== null) {
            throw new AssignmentLimit();
        }
        throw new InvalidArgumentException('Expected an exact analysed metric class.');
    }

    public function isBudgeted(): bool
    {
        return $this->work !== null;
    }

    public function requireObserved(string $fqn): void
    {
        if ($fqn === '' || $this->spellingOf($fqn) !== $fqn) {
            throw new InvalidArgumentException('Expected an exact observed class name.');
        }
    }

    public function spellingOf(string $name): ?string
    {
        $this->work?->bytes(\strlen($name), 2);

        return $this->spellings[ClassNameSpelling::fold(ltrim($name, '\\'))] ?? null;
    }

    public function prefixSpellingOf(string $prefix): ?string
    {
        return $this->prefixSpellings[ClassNameSpelling::fold(ltrim($prefix, '\\'))] ?? null;
    }

    /** @param array<string, array<string, true>> $index */
    private function add(array &$index, ?string $spelling): void
    {
        if ($spelling === null) {
            return;
        }
        $identity = ClassNameSpelling::fold($spelling);
        $this->reserveSpelling($index, $identity);
        $index[$identity][$spelling] = true;
    }

    /** @param array<array-key,array<array-key,true>> $index */
    private function reserveSpelling(array $index, ?string $key): void
    {
        $this->work?->checkMemory(AssignmentWork::growth(\count($index)) + AssignmentWork::growth(\count($index[$key] ?? [])));
    }
}
