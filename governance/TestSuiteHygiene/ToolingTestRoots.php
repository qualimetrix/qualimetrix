<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\TestSuiteHygiene;

final class ToolingTestRoots
{
    /** @var array<string, string> Directory prefixes end in a slash; file keys match exactly. */
    public const array OWNERS = [
        'governance/' => 'Architecture.Governance',
        'tools/phpstan/tests/' => 'Tooling/PhpStan',
        'scripts/directive-audit/tests/' => 'Tooling/DirectiveAudit',
        'scripts/finding-gate/tests/' => 'Tooling/FindingGate',
        'scripts/suppression-snapshot/tests/' => 'Tooling/SuppressionSnapshot',
        'scripts/health-calibration/tests/' => 'Tooling/HealthCalibration',
        'scripts/benchmark/tests/' => 'Tooling/Benchmark',
        'scripts/manual-publication/tests/' => 'Tooling/ManualPublication',
        'scripts/subprocess/tests/' => 'Tooling/Subprocess',
        'scripts/cross-tool-comparison/tests/' => 'Tooling/CrossToolComparison',
        'scripts/phpunit-aggregate/tests/' => 'Tooling/PhpunitAggregate',
        'scripts/check-code-parallel/tests/' => 'Tooling/CheckCodeParallel',
        'html-report/tests/' => 'HtmlReport',
        'html-report/package.json' => 'HtmlReport',
        'html-report/vite.config.js' => 'HtmlReport',
    ];

    /** @return list<string> */
    public static function directories(): array
    {
        return ['tests/', 'scripts/tests/', ...array_filter(
            array_keys(self::OWNERS),
            static fn(string $root): bool => str_ends_with($root, '/'),
        )];
    }
}
