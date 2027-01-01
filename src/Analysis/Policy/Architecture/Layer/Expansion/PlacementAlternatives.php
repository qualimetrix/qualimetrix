<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Optional refinement of a complete conservative placement answer. All
 * alternatives share the same ordered layers and observed class context.
 *
 * @phpstan-type Owners non-empty-list<string|null>
 * @phpstan-type Entries list<LayerDefinition|TemplateLayerDefinition>
 */
final class PlacementAlternatives
{
    private bool $stopped = false;

    public function __construct(private readonly ExpansionWork $budget) {}

    /**
     * @param Entries $entries
     * @param Owners $owners
     *
     * @return Owners
     */
    public function refine(LayerRegistry $registry, SymbolPath $class, array $entries, array $owners): array
    {
        if ($this->stopped || \count($owners) === 1) {
            return $owners;
        }
        try {
            return $this->alternatives($registry, $class, $entries, $owners);
        } catch (AssignmentLimit) {
            $this->stopped = true;
            return $owners;
        }
    }

    /**
     * @param Entries $entries
     * @param Owners $owners
     *
     * @return Owners
     */
    private function alternatives(LayerRegistry $registry, SymbolPath $class, array $entries, array $owners): array
    {
        $work = $this->budget->work;
        $work->path($class);
        $work->checkMemory(8192 + 12 * (\strlen((string) $class->namespace) + \strlen((string) $class->type)));
        $context = $registry->contextFactory->cachedPath($class->toCanonical());
        if ($context === null) {
            return $owners;
        }
        $facts = new RepeatedFacts($this->budget);
        $layers = $registry->definitions();
        $work->reserve(\count($layers), upcoming: 4096 + 256 * \count($owners));
        $candidates = array_fill_keys(array_filter($owners, is_string(...)), true);
        $tests = $origins = [];
        foreach ($layers as $layer) {
            $name = $layer->name();
            if (isset($candidates[$name])) {
                $work->bytes(1024 + \strlen($name) + \strlen($layer->declarationName()));
                $this->budget->candidate(\count($tests), \strlen($context->fqn), $layer->membership->patterns, $layer->membership->exclude->patterns ?? []);
                $this->budget->precedence([$layer]);
                if ($context->hasConditionalAncestry()) {
                    $operands = MembershipWork::ancestryOperands($layer->membership);
                    $work->reserve($operands, upcoming: 1024 + 128 * $operands);
                }
                $tests[$name] = LayerCriteriaMatcher::alternatives($context, $layer->membership, $facts);
                $origins[$name] = $layer->declarationName();
            }
        }
        $count = $facts->alternatives();
        if ($count === 0) {
            return $owners;
        }
        $work->reserve(\count($entries), upcoming: 16384 + 384 * \count($tests));
        $work->reserve(1 + \count($tests), $count);
        $work->bytes(128 + 64 * \count($tests), $count);
        $optional = array_intersect_key($origins, $registry->provisionalLayers);
        if ($optional !== []) {
            $optional = $this->optional($optional, TupleExtractor::ownInstances($entries, $context, $this->budget));
        }
        return $this->union($count, $tests, $optional, $owners);
    }

    /**
     * Reaching an instance rules out earlier owners in this alternative. If
     * this class binds the tuple itself, a matching concrete membership also
     * proves observation eligibility, including the substituted exclusion.
     * Other witnesses retain their conservative existence bounds.
     *
     * @param array<string,string> $optional Concrete name => originating template.
     * @param iterable<string,string> $captures
     *
     * @return array<string,string>
     */
    private function optional(array $optional, iterable $captures): array
    {
        foreach ($captures as $name => $template) {
            if (($optional[$name] ?? null) === $template) {
                $this->budget->work->checkMemory(1024 + 128 * \count($optional));
                unset($optional[$name]);
            }
        }
        return $optional;
    }

    /**
     * @param array<string,Closure(int):CriterionOutcome> $tests
     * @param array<string,string> $optional
     * @param Owners $owners
     *
     * @return Owners
     */
    private function union(int $count, array $tests, array $optional, array $owners): array
    {
        $possible = [];
        for ($alternative = 0; $alternative < $count; ++$alternative) {
            $this->budget->work->checkMemory(8192 + 256 * \count($tests));
            foreach ($tests as $name => $test) {
                $outcome = $test($alternative);
                if ($outcome === CriterionOutcome::DoesNotMatch) {
                    continue;
                }
                $possible[$name] = true;
                if ($outcome === CriterionOutcome::Matches && !isset($optional[$name])) {
                    continue 2;
                }
            }
            $possible[''] = true;
        }
        $this->budget->work->checkMemory(1024 + 128 * \count($owners));
        $result = array_values(array_filter($owners, static fn(?string $name): bool => isset($possible[$name ?? ''])));
        return $result === [] ? $owners : $result;
    }
}
