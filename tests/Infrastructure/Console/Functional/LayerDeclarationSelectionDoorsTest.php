<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\Architecture\ArchitectureConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(ArchitectureConfigurator::class)]
#[CoversClass(CheckCommand::class)]
final class LayerDeclarationSelectionDoorsTest extends TestCase
{
    private static ?ContainerBuilder $container = null;

    public static function tearDownAfterClass(): void
    {
        self::$container = null;
    }

    private static function container(): ContainerBuilder
    {
        $container = self::$container ??= (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        if (!$manifest instanceof ManifestSnapshotControlInterface) {
            throw new LogicException('The command fixture has no manifest snapshot lifetime owner.');
        }
        $manifest->beginInvocation();

        return $container;
    }
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qmx-layer-doors-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0777, true);
        file_put_contents($this->directory . '/composer.json', '{"autoload":{"psr-4":{"Doors\\\\":"src/"}}}');
        file_put_contents($this->directory . '/src/Example.php', '<?php namespace Doors; class Example { public function run(): void {} }');
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - name: nowhere
                  patterns: ['Missing\**']
              coverage: error
            YAML);
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/src/Example.php');
        rmdir($this->directory . '/src');
        unlink($this->directory . '/qmx.yaml');
        unlink($this->directory . '/composer.json');
        rmdir($this->directory);
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[TestWith([['--only-rule' => ['complexity.ccn']]])]
    #[TestWith([['--disable-rule' => ['architecture.layer-violation']]])]
    #[TestWith([[], true])]
    public function itKeepsDeclarationErrorsWhenTheOldProducerIsFilteredOrDisabled(array $arguments, bool $yamlDisabled = false): void
    {
        if ($yamlDisabled) {
            file_put_contents($this->directory . '/qmx.yaml', "\nrules:\n  architecture.layer-violation:\n    enabled: false\n", \FILE_APPEND);
        }
        [$exit, $report, $display] = $this->check($arguments);
        self::assertSame(2, $exit, $display);
        self::assertContains('architecture.coverage-gap', array_column($report['violations'], 'rule'));
        self::assertContains('architecture.unreachable-layer', array_column($report['violations'], 'rule'));
    }

    #[Test]
    public function itBuildsDeclarationEvidenceWhenAllOtherConsumersAreDisabled(): void
    {
        file_put_contents($this->directory . '/qmx.yaml', "\nrules:\n  architecture.layer-violation:\n    enabled: false\n  architecture.unassigned-class:\n    enabled: false\n  architecture.internal-access:\n    enabled: false\n  architecture.group-cycle:\n    enabled: false\n", \FILE_APPEND);
        [$exit, $report, $display] = $this->check([]);
        self::assertSame(2, $exit, $display);
        self::assertContains('architecture.coverage-gap', array_column($report['violations'], 'rule'));
        self::assertContains('architecture.unreachable-layer', array_column($report['violations'], 'rule'));
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[TestWith([['--disable-rule' => ['architecture.layer-declaration']]])]
    #[TestWith([['--disable-rule' => ['architecture.*']]])]
    #[TestWith([[], true])]
    public function itHonoursTheDeclarationProducersOwnOffSwitch(array $arguments, bool $yamlDisabled = false): void
    {
        if ($yamlDisabled) {
            file_put_contents($this->directory . '/qmx.yaml', "\nrules:\n  architecture.layer-declaration:\n    enabled: false\n", \FILE_APPEND);
        }
        [$exit, $report, $display] = $this->check($arguments);
        self::assertSame(0, $exit, $display);
        self::assertNotContains('architecture.coverage-gap', array_column($report['violations'], 'rule'));
        self::assertNotContains('architecture.unreachable-layer', array_column($report['violations'], 'rule'));
    }

    #[Test]
    public function itKeepsOtherValidatorsUnderOnlyAndHonoursExplicitDiagnosticDisables(): void
    {
        [$exit, $report, $display] = $this->check(['--only-rule' => ['architecture.coverage-gap']]);
        self::assertSame(2, $exit, $display);
        self::assertContains('architecture.unreachable-layer', array_column($report['violations'], 'rule'));
        [$exit, $report, $display] = $this->check([
            '--only-rule' => ['architecture.coverage-gap'],
            '--disable-rule' => ['architecture.unreachable-layer', 'architecture.potential-shadow', 'architecture.empty-template', 'architecture.pending-layer-matched'],
        ]);
        self::assertSame(2, $exit, $display);
        self::assertSame(['architecture.coverage-gap'], array_column($report['violations'], 'rule'));
    }

    #[Test]
    public function itTreatsAnAbsentPolicyAsAnEmptyPopulation(): void
    {
        file_put_contents($this->directory . '/qmx.yaml', "rules: {}\n");
        foreach ([[], ['--only-rule' => ['architecture.internal-access']], ['--only-rule' => ['architecture.group-cycle']]] as $arguments) {
            [$exit, $report, $output] = $this->check($arguments);
            self::assertSame(0, $exit, $output);
            foreach ($report['abstentions'] as $absence) {
                self::assertStringStartsNotWith('architecture.', $absence['producer']);
            }
            [, $summary] = $this->display(['--format' => 'summary', ...$arguments]);
            self::assertStringNotContainsString('Rule population incomplete', $summary);
        }
    }

    #[Test]
    public function itUsesTheCurrentDeclaredPolicyForSummaryHints(): void
    {
        $guide = 'declare architecture views to check module boundaries: qmx man guide modular-monolith-boundaries';
        $debug = 'qmx snapshot:views:assignment <FQN> to explain a class assignment';
        [, $declared] = $this->display(['--format' => 'summary']);
        self::assertStringContainsString($debug, $declared);
        self::assertStringNotContainsString($guide, $declared);

        [, $disabled] = $this->display(['--format' => 'summary', '--disable-rule' => ['architecture.*']]);
        self::assertStringContainsString('Hints:', $disabled);
        self::assertStringNotContainsString($guide, $disabled);
        self::assertStringNotContainsString($debug, $disabled);

        file_put_contents($this->directory . '/qmx.yaml', "rules: {}\n");
        [, $empty] = $this->display(['--format' => 'summary']);
        self::assertStringContainsString($guide, $empty);
        self::assertStringNotContainsString($debug, $empty);

        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - name: 'domain-{module}'
                  patterns: ['Doors\{module}\Domain\**']
            YAML);
        [$exit, $template] = $this->display(['--format' => 'summary']);
        self::assertSame(2, $exit, $template);
        self::assertStringContainsString($debug, $template);
        self::assertStringNotContainsString($guide, $template);
    }

    #[Test]
    #[TestWith(['json'])]
    #[TestWith(['sarif'])]
    #[TestWith(['checkstyle'])]
    #[TestWith(['gitlab'])]
    public function itKeepsSummaryHintsOutOfMachineReports(string $format): void
    {
        [$exit, $body] = $this->display(['--format' => $format]);
        self::assertSame(2, $exit, $body);
        self::assertStringNotContainsString('to explain a class assignment', $body);
        self::assertStringNotContainsString('declare architecture views to check module boundaries', $body);
    }

    #[Test]
    public function itSkipsExpansionWhenOnlyTheInactiveLeakRuleIsSelected(): void
    {
        file_put_contents($this->directory . '/src/Example.php', '<?php namespace Doors\order\Domain; class Example {}');
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - {name: order-domain, patterns: ['Legacy']}
                - {name: '{module}-domain', patterns: ['Doors\{module}\Domain\**']}
            rules:
              architecture.layer-declaration: {enabled: false}
            YAML);
        [$exit, $report, $output] = $this->check(['--only-rule' => ['architecture.contract-leak']]);
        self::assertSame(0, $exit, $output);
        self::assertSame([], $report['violations']);
        [$exit, $output] = $this->display(['--only-rule' => ['architecture.internal-access']]);
        self::assertSame(3, $exit, $output);
        self::assertStringContainsString('collides', $output);
    }

    #[Test]
    public function itCountsEachDeclarationOfAnInternalTarget(): void
    {
        file_put_contents($this->directory . '/src/Example.php', <<<'PHP'
            <?php namespace Doors;
            class Example { public Target $value; }
            if (PHP_VERSION_ID > 80400) { class Target {} } else { class Target {} }
            PHP);
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - {name: app, patterns: ['Doors\**'], exposes: ['Doors\Example'], encapsulation: strict}
            YAML);
        [, $report, $output] = $this->check(['--only-rule' => ['architecture.contract-leak']]);
        self::assertSame([2, 2], array_column($report['violations'], 'line'), $output);
    }

    #[Test]
    public function itChecksOnlyExposedToInternalEdgesInTheActiveView(): void
    {
        file_put_contents($this->directory . '/src/Example.php', <<<'PHP'
            <?php
            namespace Doors\Billing;
            class Payment { public function api(): Contract\Api {} }
            namespace Doors\Billing\Contract;
            use Doors\Billing\Payment;
            interface Api { public function payment(): Payment; }
            class Facade {
                public function api(): Api {}
                private function load(): Payment { return new Payment(); }
            }
            namespace Doors\Billing;
            class Receipt { public Payment $payment; }
            namespace Doors\Orders;
            class Consumer { public \Doors\Billing\Payment $payment; }
            PHP);
        $config = <<<'YAML'
            architecture:
              views:
                contracts:
                  layers:
                    - name: 'module-{module}'
                      patterns: ['Doors\{module}\**']
                      exposes: ['Doors\{module}\Contract\**']
                      encapsulation: MODE
                inactive:
                  layers:
                    - {name: app, patterns: ['Doors\**'], exposes: ['Doors\Billing\Contract\**']}
            rules:
              architecture.layer-declaration: {enabled: false}
            YAML;
        foreach (['signature' => [6], 'strict' => [6, 9, 9], 'default' => []] as $mode => $lines) {
            file_put_contents($this->directory . '/qmx.yaml', str_replace('MODE', $mode, $config));
            [$exit, $report, $output] = $this->check(['--only-rule' => ['architecture.contract-leak']]);
            self::assertSame(0, $exit, $output);
            self::assertEqualsCanonicalizing($lines, array_column($report['violations'], 'line'), $output);
            foreach ($report['violations'] as $finding) {
                self::assertSame('contracts', $finding['view']);
                self::assertSame('architecture.contract-leak', $finding['rule']);
                self::assertSame('warning', $finding['severity']);
                self::assertStringContainsString('module-Billing', $finding['message']);
            }
        }
    }

    #[Test]
    public function itUsesTheDeclaredBoundaryForExternalParentsAndHonoursSourceSuppression(): void
    {
        file_put_contents($this->directory . '/src/Example.php', <<<'PHP'
            <?php namespace Doors;
            class Example extends \RuntimeException {}
            /** @qmx-ignore architecture.contract-leak -- Accepted facade */
            class Suppressed extends \RuntimeException {}
            PHP);
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - {name: all, patterns: ['**'], exposes: ['Doors\**'], encapsulation: signature}
            rules:
              architecture.contract-leak: {severity: error}
            YAML);
        [$exit, $report, $output] = $this->check(['--only-rule' => ['architecture.contract-leak'], '--fail-on' => 'error']);
        self::assertSame(2, $exit, $output);
        self::assertSame([2], array_column($report['violations'], 'line'), $output);
        self::assertSame('error', $report['violations'][0]['severity']);
        [, $disabled] = $this->check(['--disable-rule' => ['architecture.contract-leak']]);
        self::assertNotContains('architecture.contract-leak', array_column($disabled['violations'], 'rule'));
    }

    #[Test]
    public function itJudgesPrivateAccessAsTheOnlyActiveConsumerAndResetsBetweenRuns(): void
    {
        file_put_contents($this->directory . '/src/Example.php', '<?php namespace Doors; class Example { public function run(): void { new Target(); } } class Target {}');
        $config = <<<'YAML'
            architecture:
              views:
                roles:
                  layers:
                    - {name: caller, patterns: ['Doors\Example']}
                    - {name: service, patterns: ['Doors\Target'], exposes: []}
                  allow: {caller: [service]}
                modules:
                  layers:
                    - {name: caller, patterns: ['Doors\Example']}
                    - {name: service, patterns: ['Doors\Target'], exposes: []}
                  allow: {caller: []}
            rules:
              architecture.layer-violation: {enabled: false}
              architecture.layer-declaration: {enabled: false}
              architecture.unassigned-class: {enabled: false}
            YAML;
        file_put_contents($this->directory . '/qmx.yaml', $config);
        [, $report, $output] = $this->check(['--only-rule' => ['architecture.internal-access']]);
        self::assertSame(['architecture.internal-access'], array_column($report['violations'], 'rule'), $output);
        self::assertSame(['roles'], array_column($report['violations'], 'view'));
        self::assertStringStartsWith('View "roles": ', $report['violations'][0]['message']);
        self::assertArrayHasKey('metricsNotCollectedReason', $report);

        file_put_contents($this->directory . '/qmx.yaml', str_replace('architecture.layer-violation', 'architecture.internal-access', $config));
        [, $report, $output] = $this->check(['--only-rule' => ['architecture.layer-violation']]);
        self::assertSame(['architecture.layer-violation'], array_column($report['violations'], 'rule'), $output);
        self::assertSame(['modules'], array_column($report['violations'], 'view'));

        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              views:
                roles:
                  layers: [{name: caller, patterns: ['Doors\Example']}]
            rules:
              architecture.unassigned-class: {mode: warn}
            YAML);
        [, $report, $output] = $this->check(['--only-rule' => ['architecture.unassigned-class']]);
        self::assertSame(['architecture.unassigned-class'], array_column($report['violations'], 'rule'), $output);
    }

    #[Test]
    public function itReportsEveryConflictingLogicalMemberAndKeepsCoverageLocal(): void
    {
        file_put_contents($this->directory . '/src/Example.php', '<?php namespace Doors; class Example {} class Second {} class Third {} class Other {}');
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              views:
                roles:
                  refines: modules
                  layers:
                    - {name: all, patterns: ['Doors']}
                modules:
                  layers:
                    - {name: first, patterns: ['Doors\Example', 'Doors\Second']}
                    - {name: last, patterns: ['Doors\Third']}
            rules:
              architecture.unassigned-class: {mode: warn}
            YAML);
        [, $report, $output] = $this->check(['--only-rule' => ['architecture.*']]);
        $refinement = array_filter($report['violations'], static fn(array $row): bool => $row['rule'] === 'architecture.view-refinement');
        self::assertCount(4, $refinement, $output);
        self::assertSame(['roles'], array_unique(array_column($refinement, 'view')));
        self::assertCount(4, array_unique(array_column($refinement, 'occurrence')));
        $unassigned = array_filter($report['violations'], static fn(array $row): bool => $row['rule'] === 'architecture.unassigned-class');
        self::assertSame(['modules'], array_column($unassigned, 'view'), $output);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itDoesNotUseAnUncertainMemberAsARefinementWitness(bool $uncertainChild): void
    {
        file_put_contents($this->directory . '/src/Example.php', <<<'PHP'
            <?php namespace Doors;
            class Example {}
            class Legacy extends \Vendor\Unknown {}
            PHP);
        $exclude = ", exclude: {extends: ['Vendor\\Base']}";
        $config = <<<'YAML'
            architecture:
              views:
                children:
                  refines: parents
                  layers:
                    - {name: both, patterns: ['Doors\**']CHILD}
                    - {name: empty, patterns: ['Future\**'], pending: true}
                parents:
                  layers:
                    - {name: current, patterns: ['Doors\Example']}
                    - {name: other, patterns: ['Doors\Legacy']PARENT}
            YAML;
        file_put_contents($this->directory . '/qmx.yaml', strtr($config, [
            'CHILD' => $uncertainChild ? $exclude : '',
            'PARENT' => $uncertainChild ? '' : $exclude,
        ]));
        [, $report, $output] = $this->check(['--only-rule' => ['architecture.*']]);
        $rows = array_values(array_filter($report['violations'], static fn(array $row): bool => $row['rule'] === 'architecture.view-refinement'));
        self::assertCount(1, $rows, $output);
        self::assertStringContainsString('Doors\Legacy', $rows[0]['message']);
        self::assertStringContainsString($uncertainChild ? 'child assignment is uncertain' : 'parent assignment is uncertain', $rows[0]['message']);
    }

    #[Test]
    public function itUsesStableWitnessesAndCountsDuplicateDeclarationsOnce(): void
    {
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              views:
                coarse:
                  layers:
                    - {name: first, patterns: ['Doors\A', 'Doors\B']}
                    - {name: second, patterns: ['Doors\C']}
                fine:
                  refines: coarse
                  layers: [{name: all, patterns: ['Doors\**']}]
            YAML);
        $messages = [];
        foreach (['class B {} class A {} class C {}', 'class C {} class A {} class B {}'] as $declarations) {
            file_put_contents($this->directory . '/src/Example.php', '<?php namespace Doors; ' . $declarations . ' class A {}');
            [, $report, $output] = $this->check(['--only-rule' => ['architecture.*']]);
            $rows = array_filter($report['violations'], static fn(array $row): bool => $row['rule'] === 'architecture.view-refinement');
            self::assertCount(3, $rows, $output);
            $byOccurrence = array_column($rows, 'message', 'occurrence');
            self::assertCount(3, $byOccurrence);
            ksort($byOccurrence);
            $messages[] = $byOccurrence;
        }
        self::assertSame($messages[0], $messages[1]);
        self::assertStringContainsString('while Doors\A belongs to "first"', implode("\n", $messages[0]));
    }

    #[Test]
    public function itShowsTheDependencySiteInText(): void
    {
        file_put_contents($this->directory . '/src/Example.php', <<<'PHP'
            <?php
            namespace Doors;
            class Example {
                public function run(): void {
                    new Target();
                }
            }
            class Target {}
            PHP);
        file_put_contents($this->directory . '/qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - name: source
                  patterns: ['Doors\Example']
                - name: target
                  patterns: ['Doors\Target']
              allow:
                source: []
            YAML);

        [, $text] = $this->display(['--format' => 'text', '--only-rule' => ['architecture.layer-violation']]);
        self::assertStringContainsString('Example.php:5', $text);
        self::assertStringContainsString('architecture.layer-violation', $text);
    }

    #[Test]
    public function itUsesTheEffectiveLimitAndExplicitRankingRequestsOnEachInvocation(): void
    {
        $selection = ['--only-rule' => ['architecture.*']];
        foreach ([
            [[], true],
            [['--top' => '10'], false],
            [['--top' => '0'], false],
            [['--format-opt' => ['top=3']], false],
            [['--format-opt' => ['rank-by=score']], false],
            [['--format-opt' => ['violations=0']], false],
            [['--format-opt' => ['limit=2']], false],
            [['--detail' => true], false],
            [['--detail' => '2', '--format-opt' => ['limit=0']], true],
            [['--detail' => '2', '--format-opt' => ['violations=all']], true],
            [['--show-suppressed' => true], false],
            [['--all' => true], true],
            [['--only-rule' => ['architecture.*', 'complexity.ccn']], false],
            [['--only-rule' => ['architecture.circular-dependency']], true],
        ] as [$options, $optional]) {
            [, $data, $output] = $this->check([...$selection, ...$options]);
            self::assertSame($optional, \array_key_exists('metricsNotCollectedReason', $data), $output);
            self::assertSame($optional, \array_key_exists('metrics', $data), $output);
            if ($optional) {
                self::assertNull($data['metrics']);
                self::assertSame('only architecture rules were selected', $data['metricsNotCollectedReason']);
                self::assertSame([], $data['topIssues']);
                self::assertNull($data['health']);
            }
        }
    }

    #[Test]
    public function itExplainsAnArchitectureRunUnlessDetailRequiresImpactRanking(): void
    {
        foreach (['summary', 'text'] as $format) {
            $args = ['--format' => $format, '--only-rule' => ['architecture.layer-violation']];
            foreach ([
                [[], 1],
                [['--detail' => 'all'], 1],
                [['--detail' => '1'], 0],
                [['--top' => '10'], 0],
                [['--all' => true], 1],
                [['--format-opt' => ['violations=all']], 0],
                [['--detail' => 'all', '--format-opt' => ['violations=all']], 0],
                [['--all' => true, '--format-opt' => ['violations=all']], 0],
            ] as [$options, $expected]) {
                [$exit, $output] = $this->display([...$args, ...$options]);
                self::assertSame(2, $exit, $output);
                self::assertStringContainsString('Analysis complete: 1 analyzed', $output);
                self::assertSame($expected, substr_count($output, 'metrics not collected: only architecture rules were selected'), $output);
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{int, array<string, mixed>, string}
     */
    private function check(array $arguments): array
    {
        [$exit, $display] = $this->display($arguments);
        $start = strpos($display, '{');
        self::assertNotFalse($start, $display);

        return [$exit, json_decode(substr($display, $start), true, 512, \JSON_THROW_ON_ERROR), $display];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{int, string}
     */
    private function display(array $arguments): array
    {
        $before = getcwd();
        self::assertNotFalse($before);
        try {
            chdir($this->directory);
            $command = self::container()->get(CheckCommand::class);
            self::assertInstanceOf(CheckCommand::class, $command);
            $tester = new CommandTester($command);
            $exit = $tester->execute([
                'paths' => [$this->directory . '/src'],
                '--config' => $this->directory . '/qmx.yaml',
                '--format' => 'json', '--workers' => 0, '--no-cache' => true,
                '--no-progress' => true, '--fail-on' => 'none', ...$arguments,
            ]);
            return [$exit, $tester->getDisplay()];
        } finally {
            chdir($before);
        }
    }
}
