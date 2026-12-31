<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** A project audit follows the namespace switch and needs literal scope evidence. */
interface NamespaceLimitOptionsInterface extends HierarchicalRuleOptionsInterface, PolicyOptionsInterface
{
    public const SymbolLevel AUDIT_LEVEL = SymbolLevel::Project;
    public const SymbolLevel MEASUREMENT_LEVEL = SymbolLevel::Namespace_;

    public function namespaceLimitsEnabled(): bool;

    /** Independent of whether the current declaration roster contains this namespace. */
    public function selectsNamespace(string $namespace): bool;

    /** @return list<string> Namespace heads with a resolved limit, excluding bare keys. */
    public function namespaceLimitHeads(): array;
}
