<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;

/** Derives PHP's implicit Stringable relation from declaration facts. */
final class ImplicitStringability
{
    /** @var array<string, bool|null> */
    private array $statuses = [];

    /** @var array<string, true> */
    private array $doubts = [];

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

    /** @param list<string> $visited */
    public function knownFor(array $visited, string $cacheKey): bool
    {
        foreach ($visited as $fqn) {
            if (isset($this->doubts[$fqn])) {
                return false;
            }
        }

        return $this->relations->headers->stringabilityKnown($cacheKey);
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
        if ($fqn === 'Stringable' && !$this->relations->headers->disputed($fqn)) {
            return ['resolved' => true, 'status' => true, 'facts' => null];
        }
        $this->work?->bytes(\strlen($fqn));
        $builtinInterfaces = $this->relations->headers->builtinInterfaces($fqn);
        if ($builtinInterfaces !== null) {
            return [
                'resolved' => true,
                'status' => \in_array('Stringable', $builtinInterfaces, true),
                'facts' => null,
            ];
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
