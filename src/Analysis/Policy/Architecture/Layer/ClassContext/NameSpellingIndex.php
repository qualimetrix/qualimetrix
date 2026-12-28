<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Canonical observed spelling for each PHP class-name identity in one run. */
final readonly class NameSpellingIndex
{
    /** @var array<string, string> folded identity => spelling */
    private array $spellings;

    /** @var array<string, string> folded namespace/class prefix => spelling */
    private array $prefixSpellings;

    /** @param iterable<SymbolPath> $analysedClasses */
    public function __construct(DependencyFactsInterface $graph, iterable $analysedClasses, private ?AssignmentWork $work = null)
    {
        $spellings = self::canonicalSpellings(self::collectSpellings($graph, $analysedClasses));
        $this->spellings = $spellings;
        $this->prefixSpellings = self::canonicalSpellings(self::collectPrefixes($spellings, $work));
    }

    /**
     * @param iterable<SymbolPath> $analysedClasses
     *
     * @return array<string, array<string, true>>
     */
    private static function collectSpellings(DependencyFactsInterface $graph, iterable $analysedClasses): array
    {
        $byIdentity = [];
        foreach ($analysedClasses as $class) {
            self::add($byIdentity, self::fqn($class));
        }
        foreach ($graph->getClassLikeDeclarations() as $declaration) {
            self::add($byIdentity, self::fqn($declaration->logical->symbolPath));
        }
        foreach ($graph->getOrdinaryClasses() as $class) {
            self::add($byIdentity, self::fqn($class));
        }
        foreach ([$graph->getAllDependencies(), $graph->getDeclarationDependencies()] as $dependencies) {
            foreach ($dependencies as $dependency) {
                self::add($byIdentity, self::fqn($dependency->sourceLogical()));
                self::add($byIdentity, self::fqn($dependency->targetLogical()));
            }
        }

        return $byIdentity;
    }

    /**
     * @param array<string, string> $spellings
     *
     * @return array<string, array<string, true>>
     */
    private static function collectPrefixes(array $spellings, ?AssignmentWork $work): array
    {
        $prefixes = [];
        foreach ($spellings as $spelling) {
            $work?->prefixes($spelling);
            $offset = 0;
            while (($end = strpos($spelling, '\\', $offset)) !== false) {
                // A short sequence of deeply nested names can retain quadratic prefix bytes.
                $work?->checkMemory();
                self::add($prefixes, substr($spelling, 0, $end));
                $offset = $end + 1;
            }
            self::add($prefixes, $spelling);
        }

        return $prefixes;
    }

    /**
     * @param array<string, array<string, true>> $formsByIdentity
     *
     * @return array<string, string>
     */
    private static function canonicalSpellings(array $formsByIdentity): array
    {
        $spellings = [];
        foreach ($formsByIdentity as $identity => $forms) {
            $spellings[$identity] = ClassNameSpelling::canonical(array_keys($forms));
        }

        return $spellings;
    }

    /** @return list<string> Winning spellings in first identity encounter order. */
    public function observedNames(): array
    {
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
                    $seen[$path->namespace][$path->type] = true;
                    yield $path;
                }
            }
        }
        foreach ($metricClasses as $path) {
            $this->requireMetricClass($path, $analysed);
            if (!isset($seen[$path->namespace][$path->type])) {
                $seen[$path->namespace][$path->type] = true;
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
        $name = self::fqn($path);
        if ($name !== null && $this->spellingOf($name) === $name && $analysed->explicitlyContains($name)) {
            $expected = SymbolPath::fromClassFqn($name);
            if ($path->getType() === $expected->getType() && $path->namespace === $expected->namespace && $path->type === $expected->type) {
                return;
            }
        }
        if ($this->work !== null) {
            throw new AssignmentLimit();
        }
        throw new InvalidArgumentException('Expected an exact analysed metric class.');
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
    private static function add(array &$index, ?string $spelling): void
    {
        if ($spelling === null) {
            return;
        }
        $index[ClassNameSpelling::fold($spelling)][$spelling] = true;
    }

    private static function fqn(SymbolPath $path): ?string
    {
        if ($path->type === null || $path->type === '') {
            return null;
        }

        return $path->namespace === null || $path->namespace === ''
            ? $path->type
            : $path->namespace . '\\' . $path->type;
    }
}
