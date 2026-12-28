<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\DocumentationCensus;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 2) . '/scripts/subprocess/ChildProcess.php';

final class DocumentationPathsTest extends TestCase
{
    private const PATHS = [
        'AGENTS.md',
        'CHANGELOG.md',
        'CLAUDE.md',
        'README.md',
        'docs/ARCHITECTURE.md',
        'docs/DECISIONS.md',
        'docs/README.md',
        'docs/internal/ADDING_CHECKS.md',
        'docs/internal/CLI_CONVENTIONS.md',
        'docs/internal/METRICS_POLICY.md',
        'docs/internal/MODULE_DOCS.md',
        'docs/internal/PLANNING.md',
        'docs/internal/PRODUCT_VISION.md',
        'docs/internal/RELEASING.md',
        'docs/internal/SELF_ANALYSIS.md',
        'docs/internal/TEST_ROOTS.md',
        'docs/internal/TEST_WORKING_DIRECTORIES.md',
        'docs/migration/v0.26-rename-map.md',
        'manual/ci-cd/github-actions.md',
        'manual/ci-cd/github-actions.ru.md',
        'manual/ci-cd/other-ci.md',
        'manual/ci-cd/other-ci.ru.md',
        'manual/getting-started/configuration.md',
        'manual/getting-started/configuration.ru.md',
        'manual/getting-started/installation.md',
        'manual/getting-started/installation.ru.md',
        'manual/getting-started/quick-start.md',
        'manual/getting-started/quick-start.ru.md',
        'manual/guides/architecture-investigation.md',
        'manual/guides/architecture-investigation.ru.md',
        'manual/guides/modular-monolith-boundaries.md',
        'manual/guides/modular-monolith-boundaries.ru.md',
        'manual/reference/default-thresholds.md',
        'manual/reference/default-thresholds.ru.md',
        'manual/reference/health-scores.md',
        'manual/reference/health-scores.ru.md',
        'manual/reference/metrics.md',
        'manual/reference/metrics.ru.md',
        'manual/reference/remediation-time.md',
        'manual/reference/remediation-time.ru.md',
        'manual/rules/architecture/coverage.md',
        'manual/rules/architecture/coverage.ru.md',
        'manual/rules/architecture/cycles.md',
        'manual/rules/architecture/cycles.ru.md',
        'manual/rules/architecture/dependencies.md',
        'manual/rules/architecture/dependencies.ru.md',
        'manual/rules/architecture/git-changes.md',
        'manual/rules/architecture/git-changes.ru.md',
        'manual/rules/architecture/index.md',
        'manual/rules/architecture/index.ru.md',
        'manual/rules/architecture/layers.md',
        'manual/rules/architecture/layers.ru.md',
        'manual/rules/architecture/policy-tests.md',
        'manual/rules/architecture/policy-tests.ru.md',
        'manual/rules/architecture/reachability.md',
        'manual/rules/architecture/reachability.ru.md',
        'manual/rules/architecture/views.md',
        'manual/rules/architecture/views.ru.md',
        'manual/rules/baseline.md',
        'manual/rules/baseline.ru.md',
        'manual/rules/duplication.md',
        'manual/rules/duplication.ru.md',
        'manual/rules/index.md',
        'manual/rules/index.ru.md',
        'manual/usage/baseline.md',
        'manual/usage/baseline.ru.md',
        'manual/usage/cli-options.md',
        'manual/usage/cli-options.ru.md',
        'manual/usage/git-integration.md',
        'manual/usage/git-integration.ru.md',
        'manual/usage/output-formats.md',
        'manual/usage/output-formats.ru.md',
        'manual/usage/snapshots.md',
        'manual/usage/snapshots.ru.md',
        'manual/usage/usage-scenarios.md',
        'manual/usage/usage-scenarios.ru.md',
        'src/Analysis/Configuration/DECISIONS.md',
        'src/Analysis/Configuration/README.md',
        'src/Analysis/Evidence/CircularDependency/DECISIONS.md',
        'src/Analysis/Evidence/CircularDependency/README.md',
        'src/Analysis/Evidence/CodeSmell/DECISIONS.md',
        'src/Analysis/Evidence/CodeSmell/README.md',
        'src/Analysis/Evidence/Cohesion/DECISIONS.md',
        'src/Analysis/Evidence/Cohesion/README.md',
        'src/Analysis/Evidence/Complexity/DECISIONS.md',
        'src/Analysis/Evidence/Complexity/README.md',
        'src/Analysis/Evidence/ComputedMetrics/DECISIONS.md',
        'src/Analysis/Evidence/ComputedMetrics/README.md',
        'src/Analysis/Evidence/Coupling/DECISIONS.md',
        'src/Analysis/Evidence/Coupling/README.md',
        'src/Analysis/Evidence/DependencyModel/DECISIONS.md',
        'src/Analysis/Evidence/DependencyModel/README.md',
        'src/Analysis/Evidence/Design/DECISIONS.md',
        'src/Analysis/Evidence/Design/README.md',
        'src/Analysis/Evidence/Duplication/DECISIONS.md',
        'src/Analysis/Evidence/Duplication/README.md',
        'src/Analysis/Evidence/Maintainability/README.md',
        'src/Analysis/Evidence/Measurement/DECISIONS.md',
        'src/Analysis/Evidence/Measurement/README.md',
        'src/Analysis/Evidence/Prioritization/README.md',
        'src/Analysis/Evidence/Security/DECISIONS.md',
        'src/Analysis/Evidence/Security/README.md',
        'src/Analysis/Evidence/Size/DECISIONS.md',
        'src/Analysis/Evidence/Size/README.md',
        'src/Analysis/Finding/DECISIONS.md',
        'src/Analysis/Finding/README.md',
        'src/Analysis/Policy/Architecture/AGENTS.md',
        'src/Analysis/Policy/Architecture/CLAUDE.md',
        'src/Analysis/Policy/Architecture/DECISIONS.md',
        'src/Analysis/Policy/Baseline/AGENTS.md',
        'src/Analysis/Policy/Baseline/CLAUDE.md',
        'src/Analysis/Policy/Baseline/DECISIONS.md',
        'src/Analysis/Policy/Inline/DECISIONS.md',
        'src/Analysis/Policy/Inline/README.md',
        'src/Analysis/ProjectManifest/DECISIONS.md',
        'src/Analysis/ProjectManifest/README.md',
        'src/Analysis/README.md',
        'src/Analysis/Run/DECISIONS.md',
        'src/Analysis/Run/README.md',
        'src/Analysis/Snapshot/DECISIONS.md',
        'src/Analysis/Snapshot/README.md',
        'src/Core/DECISIONS.md',
        'src/Core/FileTarget/DECISIONS.md',
        'src/Core/Path/README.md',
        'src/Core/Profiler/README.md',
        'src/Core/README.md',
        'src/Core/SourceText/DECISIONS.md',
        'src/Core/SourceText/README.md',
        'src/Core/Symbol/DECISIONS.md',
        'src/Core/Symbol/README.md',
        'src/Infrastructure/Ast/DECISIONS.md',
        'src/Infrastructure/Ast/README.md',
        'src/Infrastructure/Cache/DECISIONS.md',
        'src/Infrastructure/Cache/README.md',
        'src/Infrastructure/Composer/DECISIONS.md',
        'src/Infrastructure/Composer/README.md',
        'src/Infrastructure/Console/DECISIONS.md',
        'src/Infrastructure/Console/README.md',
        'src/Infrastructure/DependencyInjection/README.md',
        'src/Infrastructure/Git/DECISIONS.md',
        'src/Infrastructure/Git/README.md',
        'src/Infrastructure/Logging/README.md',
        'src/Infrastructure/Parallel/DECISIONS.md',
        'src/Infrastructure/Parallel/README.md',
        'src/Infrastructure/Profiler/DECISIONS.md',
        'src/Infrastructure/Profiler/README.md',
        'src/Infrastructure/README.md',
        'src/Infrastructure/Rule/README.md',
        'src/Manual/DECISIONS.md',
        'src/Reporting/DECISIONS.md',
        'src/Reporting/GraphProjection/README.md',
        'src/Reporting/README.md',
        'website/docs/changelog.md',
        'website/docs/index.md',
        'website/docs/index.ru.md',
    ];

    // These rule families admit any suffix, including translations and subpages.
    private const PREFIXES = [
        'manual/rules/annotation',
        'manual/rules/code-smell',
        'manual/rules/cohesion',
        'manual/rules/complexity',
        'manual/rules/coupling',
        'manual/rules/design',
        'manual/rules/discovery',
        'manual/rules/maintainability',
        'manual/rules/security',
        'manual/rules/size',
        'manual/rules/suppression',
    ];

    #[Test]
    public function itRecognizesEveryCommittableDocumentationPath(): void
    {
        $root = \dirname(__DIR__, 2);
        $result = ChildProcess::run([
            'git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--',
            'AGENTS.md', 'CLAUDE.md', 'CHANGELOG.md', 'README.md',
            ':(glob)docs/**/*.md', ':(glob)manual/**/*.md', ':(glob)website/docs/**/*.md', ':(glob)src/**/*.md',
        ], $root);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertNotSame('', $result['stdout'], 'Git returned no documentation paths.');
        $paths = array_unique(explode("\0", rtrim($result['stdout'], "\0")));

        foreach ($paths as $path) {
            if (str_ends_with($path, '.local.md') || str_starts_with($path, 'docs/internal/generated/')) {
                continue;
            }
            if (is_file($root . '/' . $path) || is_link($root . '/' . $path)) {
                self::assertTrue(self::recognizes($path), 'Unclassified committable documentation path: ' . $path);
            }
        }
    }

    private static function recognizes(string $path): bool
    {
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return \in_array($path, self::PATHS, true);
    }
}
