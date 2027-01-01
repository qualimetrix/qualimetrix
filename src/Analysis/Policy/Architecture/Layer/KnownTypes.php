<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\AnalysedDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\NameSpellingIndex;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/**
 * The types one run met at all: a declaration it analysed, a class or
 * interface PHP declares, a name at either end of a dependency edge in the
 * declaration or the coupling view, or a class or interface the analysed
 * project's own composer install declares.
 *
 * A criterion naming a type the run never met cannot be told apart from a
 * mistyped one, while a criterion naming a type it met may still hold for a
 * class whose chain the run could not follow to the end. Only the second is a
 * reason to doubt rather than to report, which is what
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence::reachedCounts()}
 * asks.
 *
 * The install is the last source asked, because it reads files: a type only
 * a vendor chain reaches — an interface a vendor base class implements — is
 * named by no analysed code and sits at the end of no edge, and without it
 * every such criterion read as a typo. It is read, never loaded, through the
 * port DIT's ancestor walk reads it by; a name it cannot place — nothing maps
 * it, or the mapped file declares another name, a different case included —
 * stays unmet. A run with no install to read asks nothing, and
 * {@see installConsulted()} says so to the finding that names unmet types.
 *
 * Nothing is kept here: one pass over the edges answers every name asked, the
 * reader behind the port caches each file it opens, and the caller asks once
 * per verdict, for the few names a declaration holds.
 *
 * @internal Built from the current binding by {@see self::fromContext()}.
 */
final readonly class KnownTypes
{
    /**
     * @param (Closure(string): bool)|null $installDeclares Whether the analysed project's composer
     *                                                      install declares a class or interface by
     *                                                      this exact name; null when the run found
     *                                                      no install to read.
     * @param (Closure(string): ?string)|null $installSpelling Declared install spelling for the
     *                                                         same PHP identity, when placed.
     */
    public function __construct(
        private ?DependencyFactsInterface $graph,
        private AnalysedDeclarations $analysed,
        private ?Closure $installDeclares = null,
        private ?NameSpellingIndex $spellings = null,
        private ?Closure $installSpelling = null,
        private ?AssignmentWork $work = null,
    ) {}

    public static function fromContext(ClassContextFactory $context): self
    {
        return new self(...$context->typeSources());
    }

    public function installConsulted(): bool
    {
        return $this->installDeclares !== null;
    }

    /**
     * @param list<string> $fqns
     *
     * @return array<string, true> the subset of `$fqns` the run met
     */
    public function among(array $fqns): array
    {
        $known = [];
        $pending = [];
        foreach ($fqns as $fqn) {
            if ($this->analysed->contains($fqn) || PhpBuiltinClassRegistry::canonicalName($fqn) !== null) {
                $this->work?->growing(\count($known));
                $known[$fqn] = true;
            } else {
                $this->work?->growing(\count($pending));
                $pending[$fqn] = true;
            }
        }

        $onEdges = $this->onEdges($pending);
        $this->work?->checkMemory(80 * (\count($known) + \count($onEdges)));
        $known += $onEdges;
        unset($onEdges);
        $this->work?->checkMemory(160 * \count($pending));
        $installed = $this->inInstall(array_diff_key($pending, $known));
        $this->work?->checkMemory(160 * (\count($known) + \count($installed)));

        return $known + $installed;
    }

    public function met(string $fqn): bool
    {
        return isset($this->among([$fqn])[$fqn]);
    }

    /** @param list<NamedType> $types */
    public function unmatched(array $types, ProjectScopeJudgement $scope): UnmatchedTypeJudgement
    {
        $fqns = array_values(array_unique(array_map(static fn(NamedType $type): string => $type->fqn, $types)));
        $met = $this->among($fqns);
        $occurrences = [];
        foreach ($types as $type) {
            if (isset($met[$type->fqn])) {
                continue;
            }
            $suggestion = $this->suggestedSpelling($type->fqn);
            $occurrences[] = new UnmatchedTypeOccurrence(
                $type,
                $suggestion === $type->fqn ? null : $suggestion,
            );
        }

        return new UnmatchedTypeJudgement($occurrences, $scope->withheldBy(), $this->installConsulted());
    }

    public function suggestedSpelling(string $fqn): ?string
    {
        $spelling = $this->spellings?->spellingOf($fqn)
            ?? ($this->installSpelling === null ? null : ($this->installSpelling)($fqn));

        return $spelling === $fqn ? null : $spelling;
    }

    public function suggestedPattern(string $pattern): ?string
    {
        $compiled = CapturePattern::compile($pattern);
        if ($compiled->exactName !== null) {
            $spelling = $this->suggestedSpelling($compiled->exactName);

            return $spelling === null ? null : 'class(' . $spelling . ')';
        }
        $prefix = $compiled->literalSubtreePrefix();
        if ($prefix === null) {
            return null;
        }
        $spelling = $this->spellings?->prefixSpellingOf($prefix);
        if ($spelling === null || $spelling === $prefix) {
            return null;
        }

        return $compiled->withLiteralSubtreePrefix($spelling);
    }

    /**
     * @param array<string, true> $pending
     *
     * @return array<string, true>
     */
    private function inInstall(array $pending): array
    {
        $declares = $this->installDeclares;
        if ($declares === null) {
            return [];
        }

        return array_filter($pending, static fn(string $fqn): bool => $declares($fqn), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param array<string, true> $pending
     *
     * @return array<string, true>
     */
    private function onEdges(array $pending): array
    {
        if ($pending === [] || $this->graph === null) {
            return [];
        }

        $met = [];
        foreach ([$this->graph->getAllDependencies(), $this->graph->getDeclarationDependencies()] as $dependencies) {
            foreach ($dependencies as $dependency) {
                $this->work?->reserve(2);
                foreach ([$dependency->sourceLogical(), $dependency->targetLogical()] as $end) {
                    $name = $this->fqnOf($end->namespace, $end->type);
                    if (isset($pending[$name])) {
                        $this->work?->growing(\count($met));
                        $met[$name] = true;
                    }
                }
            }
        }

        return $met;
    }

    private function fqnOf(?string $namespace, ?string $type): string
    {
        if ($type === null || $type === '') {
            return '';
        }
        $namespace ??= '';
        $this->work?->bytes(\strlen($namespace) + 1 + \strlen($type), 2);

        return trim($namespace . '\\' . $type, '\\');
    }
}
