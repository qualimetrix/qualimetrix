<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;

/** What the configured layer policy says about a hypothetical project. */
final readonly class JudgedArchitecture
{
    /**
     * @param list<Finding> $findings what `check` would publish, path suppressions aside
     * @param list<Finding> $suppressed what a rule's own `suppress_namespaces` removes
     * @param array<string, array<string, LayerAnswer>> $layers view => class => answer
     */
    public function __construct(
        public array $findings,
        public array $suppressed,
        public array $layers,
    ) {}
}
