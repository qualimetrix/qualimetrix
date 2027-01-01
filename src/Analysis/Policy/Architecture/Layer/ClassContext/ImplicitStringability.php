<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;

/**
 * Derives PHP's implicit Stringable relation from declaration facts.
 *
 * @phpstan-import-type AncestryCuts from ClassContext
 */
final class ImplicitStringability
{
    /** @var array<string, bool|null> */
    private array $statuses = [];

    /** @var array<string, true> */
    private array $doubts = [];
    /** @var array<string, array<string, true>|null> One shared closure per traversal, including the conditional first hop. */
    private array $possible = [];

    public function __construct(
        private readonly DeclarationRelations $relations,
        private readonly Ancestry $ancestry,
        private readonly ?AssignmentWork $work = null,
    ) {}

    public function applyToDeclarations(): void
    {
        foreach ($this->relations->declarationNames() as $fqn) {
            $this->apply($fqn);
        }
    }

    public function apply(string $fqn): void
    {
        $status = $this->status($fqn, []);
        if ($status === null) {
            $this->work?->reserve(1, upcoming: 80 * \count($this->doubts));
            $this->doubts[$fqn] = true;

            return;
        }
        if ($status) {
            $type = $this->ancestry->classTypeOf($fqn);
            if ($type !== null) {
                $this->relations->addImplicitStringable($fqn, $type);
            }
        }
    }

    /**
     * @param non-empty-list<string> $visited
     * @param AncestryCuts $cuts
     */
    public function knownFor(array $visited, string $cacheKey, array &$cuts): bool
    {
        $known = $this->relations->headers->stringabilityKnown($cacheKey)
            || ($cuts === ['parentChain' => [], 'interfaces' => []] && $this->completeNegative($visited));
        if ($known && !array_any($visited, fn(string $name): bool => isset($this->doubts[$name]))) {
            return true;
        }
        if (!$this->relations->headers->project('Stringable')) {
            return false;
        }
        $relation = $this->relations->implicitRelation($visited[0]);
        if ($relation === null) {
            return false;
        }
        $this->work?->reserve(1, upcoming: 512);

        $cuts['conditional'] = [
            'interfaces' => $this->possible('interfaces'),
            'parents' => $relation === 'extends' ? $this->possible('parents') : ['Stringable' => true],
        ];

        return false;
    }

    /**
     * A negative method walk exhausts explicit sources, including traits. PHP defaults
     * can add ancestors that the walk never visited. Check those endpoints too before
     * discarding an earlier doubt; a positive result may have skipped an alias.
     *
     * @param non-empty-list<string> $visited
     */
    private function completeNegative(array $visited): bool
    {
        $this->work?->reserve(\count($visited));
        foreach ($visited as $name) {
            if (($this->statuses[$name] ?? null) === false) {
                continue;
            }
            $this->work?->bytes(\strlen($name));
            if ($this->relations->headers->builtinStringability($name) !== false) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, true>|null */
    private function possible(string $kind): ?array
    {
        if (!\array_key_exists($kind, $this->possible)) {
            $cuts = [];
            $names = $kind === 'parents'
                ? $this->ancestry->closure(['Stringable'], $cuts, PhpBuiltinClassHierarchy::extendsOf(...))
                : $this->ancestry->closure(['Stringable'], $cuts, PhpBuiltinClassHierarchy::interfacesOf(...), $this->relations->implementsMap());
            $this->work?->reserve(\count($names), upcoming: 1024 + 80 * \count($names));
            $this->possible[$kind] = $cuts === [] ? array_fill_keys($names, true) : null;
        }

        return $this->possible[$kind];
    }

    /** @param array<string, true> $visiting */
    private function status(string $fqn, array $visiting): ?bool
    {
        $this->work?->reserve(1);
        $initial = $this->initialStatus($fqn, $visiting);
        if ($initial['resolved']) {
            return $initial['status'];
        }
        $facts = $initial['facts'];
        \assert($facts !== null);

        $this->work?->reserve(\count($visiting) + 1);
        $visiting[$fqn] = true;
        $unknown = $facts->aliasesTraitMethodAsToString;
        foreach ($this->relations->stringableSources($fqn, $this->work) as $related) {
            $status = $this->status($related, $visiting);
            if ($status === true) {
                $this->checkStatusGrowth();

                return $this->statuses[$fqn] = true;
            }
            $unknown = $unknown || $status === null;
        }

        $this->checkStatusGrowth();

        return $this->statuses[$fqn] = $unknown ? null : false;
    }

    private function checkStatusGrowth(): void
    {
        // Recursive lookups can grow this index before the caller stores its answer.
        $this->work?->growing(\count($this->statuses));
    }

    /**
     * @param array<string, true> $visiting
     *
     * @return array{resolved: bool, status: ?bool, facts: ClassLikeDeclaration|ExternalSupertypes|null}
     */
    private function initialStatus(string $fqn, array $visiting): array
    {
        if ($fqn !== 'Stringable') {
            $this->work?->bytes(\strlen($fqn));
        }
        $builtin = $this->relations->headers->builtinStringability($fqn);
        if ($builtin !== null) {
            return ['resolved' => true, 'status' => $builtin, 'facts' => null];
        }
        if (\array_key_exists($fqn, $this->statuses)) {
            return ['resolved' => true, 'status' => $this->statuses[$fqn], 'facts' => null];
        }
        if (isset($visiting[$fqn]) || \count($visiting) >= Ancestry::MAX_DEPTH) {
            return ['resolved' => true, 'status' => null, 'facts' => null];
        }

        return $this->declaredStatus($fqn);
    }

    /** @return array{resolved: bool, status: ?bool, facts: ClassLikeDeclaration|ExternalSupertypes|null} */
    private function declaredStatus(string $fqn): array
    {
        $facts = $this->ancestry->declarationFacts($fqn);
        if ($facts === null) {
            $this->checkStatusGrowth();
            $this->statuses[$fqn] = null;

            return ['resolved' => true, 'status' => null, 'facts' => null];
        }
        if ($facts->declaresToString) {
            $this->checkStatusGrowth();
            $this->statuses[$fqn] = true;

            return ['resolved' => true, 'status' => true, 'facts' => null];
        }

        return ['resolved' => false, 'status' => null, 'facts' => $facts];
    }
}
