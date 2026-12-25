<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Closure;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Objection;
use Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement\JudgedArchitecture;

/** Takes findings the rest of the way `check` takes them: root suppressions, then `fail_on`. */
final readonly class ObjectionWeight
{
    /**
     * @param Closure(Finding): bool $kept whether the root suppressions leave a finding
     * @param Closure(list<Finding>): list<Finding> $failing
     */
    public function __construct(
        private Closure $kept,
        private Closure $failing,
    ) {}

    /** @return list<Objection> */
    public function weigh(JudgedArchitecture $judged): array
    {
        $kept = array_values(array_filter($judged->findings, $this->kept));
        $failing = ($this->failing)($kept);
        $objections = array_map(static fn(Finding $finding): Objection => Objection::of($finding, 'suppressed by the "suppress_namespaces" of the rule'), $judged->suppressed);
        foreach ($judged->findings as $finding) {
            $objections[] = Objection::of($finding, match (true) {
                !\in_array($finding, $kept, true) => 'suppressed by "suppress_namespaces"',
                !\in_array($finding, $failing, true) => \sprintf('as %s, which "fail_on" lets pass', $finding->severity->value),
                default => null,
            });
        }

        return $objections;
    }
}
