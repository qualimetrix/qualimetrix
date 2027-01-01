<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\RuleDeclaration;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleDefinitionInterface;
use Qualimetrix\Analysis\Finding\Rule\RuleInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Validates that documentation stays in sync with the rule declaration surface.
 *
 * These tests catch stale documentation automatically in CI:
 * - Rule names missing from manual/reference/default-thresholds.md
 * - CLI aliases missing from src/Analysis/Configuration/README.md
 * - YAML examples in README.md that don't parse or reference non-existent rules
 */
final class DocumentationRuleSurfaceTest extends TestCase
{
    private static string $projectRoot;

    public static function setUpBeforeClass(): void
    {
        self::$projectRoot = \dirname(__DIR__, 2);
    }

    /**
     * Every rule NAME constant must appear in manual/reference/default-thresholds.md.
     */
    #[Test]
    public function itDocumentsAllRuleNamesInDefaultThresholds(): void
    {
        $ruleNames = $this->collectAllRuleNames();
        $thresholdsContent = $this->readFile('manual/reference/default-thresholds.md');

        // computed.health is a synthetic rule — not listed in manual/reference/default-thresholds.md
        // architecture.circular-dependency has no numeric thresholds — documented separately
        // architecture.layer-violation has no numeric thresholds either — documented separately
        $exemptions = [
            'computed.health',
            'architecture.circular-dependency',
            'architecture.layer-violation',
            'architecture.internal-access',
            'architecture.contract-leak',
            'architecture.group-cycle',
        ];

        $missing = [];

        foreach ($ruleNames as $name) {
            if (\in_array($name, $exemptions, true)) {
                continue;
            }

            if (!str_contains($thresholdsContent, $name)) {
                $missing[] = $name;
            }
        }

        self::assertSame(
            [],
            $missing,
            "Rules missing from manual/reference/default-thresholds.md:\n" . implode("\n", $missing),
        );
    }

    /**
     * Every CLI alias from rule classes must appear in src/Analysis/Configuration/README.md,
     * and its target option key must be documented as the table's Field cell.
     */
    #[Test]
    public function itDocumentsAllCliAliasesInConfigurationReadme(): void
    {
        $aliases = $this->collectAllCliAliases();
        $configReadme = $this->readFile('src/Analysis/Configuration/README.md');

        $missing = [];
        $missingTargetKeys = [];

        foreach ($aliases as $alias => $info) {
            // Aliases appear as `--alias-name` in the markdown table
            $cliOption = '--' . $alias;
            if (!str_contains($configReadme, $cliOption)) {
                $missing[] = $cliOption . ' (rule: ' . $info['rule'] . ')';
            }

            // The alias target key (e.g. `callable.warning`) must also appear,
            // so a stale Field cell that drifts from the rule's real options fails here.
            if (!str_contains($configReadme, $info['option'])) {
                $missingTargetKeys[] = $cliOption . ' -> ' . $info['option'];
            }
        }

        self::assertSame(
            [],
            $missing,
            "CLI aliases missing from src/Analysis/Configuration/README.md:\n" . implode("\n", $missing),
        );
        self::assertSame(
            [],
            $missingTargetKeys,
            "CLI alias target keys missing from src/Analysis/Configuration/README.md:\n" . implode("\n", $missingTargetKeys),
        );
    }

    /**
     * Every LayerViolationRule CLI alias must appear as its own option in both
     * language variants of the website CLI reference. Matching the complete
     * inline-code token prevents `--layer-violation-severity` from falsely
     * satisfying the primary `--layer-violation` alias.
     */
    #[Test]
    public function itDocumentsLayerViolationCliAliasesInWebsiteCliReferences(): void
    {
        $layerViolationAliases = array_filter(
            $this->collectAllCliAliases(),
            static fn(array $alias): bool => $alias['rule'] === 'architecture.layer-violation',
        );
        self::assertNotEmpty($layerViolationAliases, 'No CLI aliases discovered for architecture.layer-violation.');

        foreach ([
            'manual/usage/cli-options.md',
            'manual/usage/cli-options.ru.md',
        ] as $path) {
            $content = $this->readFile($path);
            $missing = [];

            foreach (array_keys($layerViolationAliases) as $alias) {
                $pattern = '/`--' . preg_quote($alias, '/') . '(?:=[^`]*)?`/';
                if (preg_match($pattern, $content) !== 1) {
                    $missing[] = '--' . $alias;
                }
            }

            self::assertSame(
                [],
                $missing,
                "LayerViolationRule CLI aliases missing from {$path}:\n" . implode("\n", $missing),
            );
        }
    }

    /**
     * YAML examples in README.md must parse and reference existing rule names.
     */
    #[Test]
    public function itValidatesReadmeYamlExamples(): void
    {
        $readme = $this->readFile('README.md');
        $ruleNames = $this->collectAllRuleNames();

        // Extract YAML code blocks
        preg_match_all('/```yaml\n(.*?)```/s', $readme, $matches);

        self::assertNotEmpty($matches[1], 'No YAML blocks found in README.md');

        foreach ($matches[1] as $yamlBlock) {
            $parsed = Yaml::parse($yamlBlock);
            self::assertIsArray($parsed, "YAML block failed to parse:\n" . $yamlBlock);

            // If the block has a 'rules' section, check rule names
            if (isset($parsed['rules']) && \is_array($parsed['rules'])) {
                foreach (array_keys($parsed['rules']) as $ruleName) {
                    self::assertContains(
                        $ruleName,
                        $ruleNames,
                        "README.md references non-existent rule '{$ruleName}'. "
                        . 'Valid rules: ' . implode(', ', $ruleNames),
                    );
                }
            }
        }
    }

    /**
     * The compact rule catalog inside the llms-only block of rules/index.md
     * must list every actual rule NAME. Drift here makes the agent copy of the page lie to
     * agents about which rules exist.
     */
    #[Test]
    public function itListsAllRulesInLlmsOnlyRuleCatalog(): void
    {
        $index = $this->readFile('manual/rules/index.md');

        $blockMatched = preg_match(
            '/<!--\s*llms-only\s*\n(.*?)-->/s',
            $index,
            $matches,
        );
        self::assertSame(
            1,
            $blockMatched,
            'manual/rules/index.md is missing the <!-- llms-only ... --> compact rule catalog.',
        );

        $body = $matches[1];

        // Slugs appear inside inline-code spans, e.g. `complexity.ccn`.
        preg_match_all('/`([a-z][a-z-]*(?:\.[a-z][a-z-]*)+)`/', $body, $slugMatches);
        $declared = array_values(array_unique($slugMatches[1]));
        sort($declared);

        $actual = $this->collectAllRuleNames();
        // Catalog entries that are not real RuleInterface implementations
        // (tcc/lcc are inputs to other rules; computed.health is synthetic).
        $catalogOnly = ['cohesion.tcc', 'cohesion.lcc'];
        $sourceOnly = ['computed.health'];

        $expected = array_values(array_diff($actual, $sourceOnly));
        $declaredWithoutCatalogOnly = array_values(array_diff($declared, $catalogOnly));
        sort($expected);
        sort($declaredWithoutCatalogOnly);

        self::assertSame(
            $expected,
            $declaredWithoutCatalogOnly,
            'Compact rule catalog in manual/rules/index.md drifted from capability-owned rule roots. '
            . 'Update the <!-- llms-only ... --> block to match.',
        );
    }

    /**
     * Collects all rule NAME constants from every current rule capability root.
     *
     * @return list<string>
     */
    private function collectAllRuleNames(): array
    {
        $names = [];

        foreach ($this->scanRuleClasses() as ['fqcn' => $fqcn, 'reflection' => $reflection]) {
            if ($reflection->hasConstant('NAME')) {
                $name = $reflection->getConstant('NAME');
                if (\is_string($name)) {
                    $names[] = $name;
                }
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Collects all CLI aliases from rule classes.
     *
     * @return array<string, array{rule: string, option: string}>
     */
    private function collectAllCliAliases(): array
    {
        $aliases = [];

        foreach ($this->scanRuleClasses() as ['fqcn' => $fqcn, 'reflection' => $reflection]) {
            $ruleName = $reflection->hasConstant('NAME')
                ? $reflection->getConstant('NAME')
                : null;

            if (!\is_string($ruleName)) {
                continue;
            }

            $ruleAliases = CliAliasReader::read($fqcn);

            foreach ($ruleAliases as $alias => $option) {
                $aliases[$alias] = [
                    'rule' => $ruleName,
                    'option' => $option,
                ];
            }
        }

        return $aliases;
    }

    /**
     * Scans every current rule root for concrete RuleInterface
     * implementations.
     *
     * Every current capability root is explicit so a future capability does not
     * silently enroll itself in documentation discovery.
     *
     * @return iterable<array{fqcn: class-string<RuleDefinitionInterface>, reflection: ReflectionClass<RuleInterface>}>
     */
    private function scanRuleClasses(): iterable
    {
        $rulesDirs = [
            self::$projectRoot . '/src/Analysis/Policy/Architecture/LayerViolation',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/DirectionUse',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/InternalAccess',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/ContractLeak',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/GroupCycle',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/Reach',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/EntryPoint',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/LayerDeclaration',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/Movement',
            self::$projectRoot . '/src/Analysis/Policy/Architecture/UnassignedClass',
            self::$projectRoot . '/src/Analysis/Policy/Inline/Directive',
            self::$projectRoot . '/src/Analysis/Evidence/CircularDependency',
            self::$projectRoot . '/src/Analysis/Evidence/Duplication',
            self::$projectRoot . '/src/Analysis/Evidence/CodeSmell',
            self::$projectRoot . '/src/Analysis/Evidence/Cohesion',
            self::$projectRoot . '/src/Analysis/Evidence/Complexity',
            self::$projectRoot . '/src/Analysis/Evidence/Coupling',
            self::$projectRoot . '/src/Analysis/Evidence/Design',
            self::$projectRoot . '/src/Analysis/Evidence/Maintainability',
            self::$projectRoot . '/src/Analysis/Evidence/Security',
            self::$projectRoot . '/src/Analysis/Evidence/Size',
            self::$projectRoot . '/src/Analysis/Run/ExcludeBinding',
            self::$projectRoot . '/src/Analysis/Finding/SuppressionBinding',
        ];

        foreach ($rulesDirs as $rulesDir) {
            if (!is_dir($rulesDir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($rulesDir, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (!str_ends_with($file->getFilename(), 'Rule.php') || str_starts_with($file->getFilename(), 'Abstract')) {
                    continue;
                }

                $content = file_get_contents($file->getPathname());
                \assert($content !== false);

                if (preg_match('/^namespace\s+([\w\\\\]+);/m', $content, $nsMatch) === 1
                    && preg_match('/^(?:final\s+)?class\s+(\w+)/m', $content, $classMatch) === 1) {
                    $fqcn = $nsMatch[1] . '\\' . $classMatch[1];

                    if (!class_exists($fqcn)) {
                        continue;
                    }

                    $reflection = new ReflectionClass($fqcn);

                    if ($reflection->isAbstract() || !$reflection->implementsInterface(RuleInterface::class)) {
                        continue;
                    }

                    yield ['fqcn' => $fqcn, 'reflection' => $reflection]; // @phpstan-ignore generator.valueType
                }
            }
        }
    }

    private function readFile(string $relativePath): string
    {
        $path = self::$projectRoot . '/' . $relativePath;
        self::assertFileExists($path, "Documentation file not found: {$relativePath}");

        $content = file_get_contents($path);
        \assert($content !== false);

        return $content;
    }
}
