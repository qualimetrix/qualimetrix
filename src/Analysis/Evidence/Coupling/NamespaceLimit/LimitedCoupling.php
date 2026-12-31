<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;

/** Named-limit discovery and unmatched audits follow the same resolved namespace switch. */
abstract readonly class LimitedCoupling implements NamespaceLimitOptionsInterface
{
    public function __construct(private NamespaceObligations $obligations) {}

    public function policyObligations(): array
    {
        return $this->obligations->items;
    }

    abstract protected function namespaceOptions(): NamespaceBand;

    public static function audit(string $producer, string $channel): LimitAudit
    {
        return new LimitAudit($producer, $channel);
    }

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
