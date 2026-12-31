<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;

/** Named-limit discovery and unmatched audits follow the same resolved namespace switch. */
abstract readonly class LimitedCoupling implements NamespaceLimitOptionsInterface
{
    public function __construct(private NamespaceObligations $obligations, public LimitMetric $metric) {}

    public function auditLimits(): NamespaceLimits
    {
        return $this->namespaceOptions()->limits;
    }

    public function policyObligations(): array
    {
        return $this->obligations->items;
    }

    abstract protected function namespaceOptions(): NamespaceBand;

    public function namespaceLimitsEnabled(): bool
    {
        return $this->namespaceOptions()->hasEnabledLimits();
    }

    public function namespaceLimitHeads(): array
    {
        return $this->namespaceOptions()->limitHeads();
    }

    public function selectsNamespace(string $namespace): bool
    {
        return $this->namespaceOptions()->limits->selects($namespace);
    }
}
