<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `architecture.unmatched-exclude` through the real command, because the whole
 * point of the channel is what a run *says*.
 *
 * A unit test of the predicate would pass with the channel never reaching a
 * report: the finding is built inside {@see LayerDeclarationRule}, but the
 * evidence it reads is filled by a walk two classes away, and the level and
 * severity it publishes at only exist once the container has assembled the
 * channel registry. So every case here runs `check` end to end and reads the
 * JSON report and the exit code.
 *
 * The pair is the test. A run where the clause removes nothing must report,
 * and a run where the same shape of clause removes a class must be silent —
 * a producer that always fires would pass the first half alone.
 */
#[CoversClass(LayerDeclarationRule::class)]
final class UnmatchedLayerExcludeIntegrationTest extends TestCase
{
    private string $fixture = '';

    protected function setUp(): void
    {
        $this->fixture = sys_get_temp_dir() . '/qmx-unmatched-exclude-' . bin2hex(random_bytes(6));
        mkdir($this->fixture . '/src/Controller', 0o755, true);
        mkdir($this->fixture . '/src/Controller/Legacy', 0o755, true);

        // Without it the run reports an uncovered-autoload configuration
        // warning, whose exit code 2 would drown the 0-vs-2 distinction the
        // fail-on case rests on.
        file_put_contents(
            $this->fixture . '/composer.json',
            json_encode(['autoload' => ['psr-4' => ['Sample\\' => 'src/']]], \JSON_THROW_ON_ERROR),
        );

        $this->writeClass('Controller/UserController.php', 'Sample\\Controller', 'UserController');
        $this->writeClass('Controller/Legacy/OldController.php', 'Sample\\Controller\\Legacy', 'OldController');
        file_put_contents($this->fixture . '/src/Outside.php', '<?php final class OutsideFixture {}');
    }

    protected function tearDown(): void
    {
        foreach ([
            '/src/Controller/Legacy/OldController.php',
            '/src/Controller/UserController.php',
            '/src/Outside.php',
            '/composer.json',
        ] as $file) {
            @unlink($this->fixture . $file);
        }

        @unlink($this->fixture . '/qmx.yaml');

        foreach (['/src/Controller/Legacy', '/src/Controller', '/src', ''] as $dir) {
            @rmdir($this->fixture . $dir);
        }
    }

    /**
     * Half one of the pair: the clause matches nothing, the layer holds two
     * classes, the run says so.
     */
    #[Test]
    public function itReportsAnExcludeClauseThatRemovedNothingFromALayerThatMatched(): void
    {
        $tester = $this->check($this->config("        patterns: ['Sample\\Controller\\NoSuchSubtree\\**']"));

        $findings = $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME);

        self::assertCount(1, $findings);
        self::assertSame('warning', $findings[0]['severity'] ?? null);
        self::assertStringContainsString('removed no class from it', (string) ($findings[0]['message'] ?? ''));
        self::assertStringContainsString('NoSuchSubtree', (string) ($findings[0]['message'] ?? ''));
    }

    #[Test]
    public function itSuggestsTheObservedSpellingForAnUnmatchedExcludePattern(): void
    {
        $tester = $this->check($this->config("        patterns: ['sample\\controller\\legacy\\**']"));

        $findings = $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME);
        self::assertCount(1, $findings);
        self::assertStringContainsString('did you mean Sample\\Controller\\Legacy\\**', (string) ($findings[0]['message'] ?? ''));
    }

    #[Test]
    public function itSuggestsTheObservedSpellingForAnUnmatchedExcludeType(): void
    {
        $tester = $this->check($this->config("        extends: ['sample\\controller\\UserController']"));

        $findings = $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME);
        self::assertCount(1, $findings);
        self::assertStringContainsString('did you mean Sample\\Controller\\UserController', (string) ($findings[0]['message'] ?? ''));
    }

    /**
     * Half two: the same clause shape, one class actually removed, silence.
     *
     * `OldController` matches no other layer, deliberately — a tally taken
     * after the "matched nothing" branch of the class walk would still look
     * right if the excluded class were caught by some other layer.
     */
    #[Test]
    public function itStaysSilentWhenTheExcludeClauseRemovedAClass(): void
    {
        $tester = $this->check($this->config("        patterns: ['Sample\\Controller\\Legacy\\**']"));

        self::assertSame([], $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
    }

    /**
     * A layer whose positive criteria caught nothing has an empty exclusion
     * count for a reason that has nothing to do with the clause: the clause
     * was never evaluated. `architecture.unreachable-layer` is what reports
     * that layer, and this channel must not say the same thing twice.
     */
    #[Test]
    public function itDoesNotReportALayerWhosePositiveCriteriaMatchedNothing(): void
    {
        $yaml = <<<'YAML'
            architecture:
              layers:
                - name: controller
                  patterns: ['Sample\Controller\**']
                - name: nothing
                  patterns: ['Sample\NoSuchLayerSubject\**']
                  exclude:
                    patterns: ['Sample\NoSuchLayerSubject\Generated\**']
              allow:
                controller: []
                nothing: []
              coverage: ignore
            YAML;

        $tester = $this->check($yaml);

        self::assertSame([], $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
        self::assertNotSame(
            [],
            $this->findingsOn($tester, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME),
            'The layer must still be reported — by the channel that owns that question.',
        );
    }

    /** A layer the author has said does not exist yet is not a mistake. */
    #[Test]
    public function itSkipsALayerDeclaredPending(): void
    {
        $yaml = <<<'YAML'
            architecture:
              layers:
                - name: controller
                  patterns: ['Sample\Controller\**']
                  pending: true
                  exclude:
                    patterns: ['Sample\Controller\NoSuchSubtree\**']
              allow:
                controller: []
              coverage: ignore
            YAML;

        self::assertSame(
            [],
            $this->findingsOn($this->check($yaml), ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME),
        );
    }

    /**
     * The channel is the rule's, not
     * {@see \Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface}'s,
     * and this is the run that proves it rather than the declaration that
     * claims it: a configuration-error channel fails the run regardless of
     * `fail_on`, so a fixture producing this finding under `--fail-on=none`
     * would exit 2 if the channel had been declared by
     * {@see LayerDeclarationValidator} instead.
     */
    #[Test]
    public function itLeavesTheRunGreenUnderFailOnNone(): void
    {
        $tester = $this->check($this->config("        patterns: ['Sample\\Controller\\NoSuchSubtree\\**']"));

        self::assertNotSame([], $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
    }

    /**
     * The same fixture with `--fail-on=warning`: the finding is an ordinary
     * warning subject to the gate, which is the other half of "not a
     * configuration error" — it passes the gate under `none` and trips it
     * under `warning`. A validator channel would trip it under both, so it is
     * the pair that carries the proof, not either run alone.
     *
     * The exit code is the warning's own, and the finding is the only one at
     * or above the gate: an exit taken from an unrelated error in the fixture
     * would pass without this channel reaching the gate at all.
     */
    #[Test]
    public function itFailsTheRunUnderFailOnWarning(): void
    {
        $tester = $this->check(
            $this->config("        patterns: ['Sample\\Controller\\NoSuchSubtree\\**']"),
            ['--fail-on' => 'warning'],
        );

        $gating = array_values(array_filter(
            $this->allFindings($tester),
            static fn(array $finding): bool => \in_array($finding['severity'] ?? null, ['warning', 'error'], true),
        ));

        self::assertSame(
            [ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME],
            array_map(static fn(array $finding): mixed => $finding['rule'] ?? null, $gating),
        );
        self::assertSame(Severity::Warning->getExitCode(), $tester->getStatusCode(), $tester->getErrorOutput());
    }

    /**
     * A template layer is one `exclude:` clause in the file and one layer per
     * observed module after expansion. Judged instance by instance, a clause
     * doing its work in one module was reported against every module with
     * nothing to exclude — and its recommendation, "drop the clause", would
     * have broken the module where it works. The pair: the same template with
     * a clause that fires somewhere is silent, and one that fires nowhere is
     * reported once, against the declaration.
     */
    #[Test]
    public function itJudgesATemplateExcludeClauseOnceAcrossEveryInstance(): void
    {
        mkdir($this->fixture . '/src/Module/Alpha/Domain', 0o755, true);
        mkdir($this->fixture . '/src/Module/Beta/Domain', 0o755, true);
        $this->writeClass('Module/Alpha/Domain/Order.php', 'Sample\\Module\\Alpha\\Domain', 'Order');
        $this->writeClass('Module/Alpha/Domain/OrderGenerated.php', 'Sample\\Module\\Alpha\\Domain', 'OrderGenerated');
        $this->writeClass('Module/Beta/Domain/Thing.php', 'Sample\\Module\\Beta\\Domain', 'Thing');

        $working = $this->template('Generated');
        $inert = $this->template('NothingLikeThis');

        self::assertSame(
            [],
            $this->findingsOn($this->check($working), ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME),
            'Beta holds nothing to exclude, but the clause is not the author\'s mistake — it works in Alpha.',
        );

        $reported = $this->findingsOn($this->check($inert), ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME);

        self::assertCount(1, $reported, 'One clause, one finding, however many layers it expanded to.');
        self::assertStringContainsString('domain-{module}', (string) ($reported[0]['message'] ?? ''));

        foreach (['/src/Module/Alpha/Domain/Order.php', '/src/Module/Alpha/Domain/OrderGenerated.php', '/src/Module/Beta/Domain/Thing.php'] as $file) {
            @unlink($this->fixture . $file);
        }

        foreach (['/src/Module/Alpha/Domain', '/src/Module/Alpha', '/src/Module/Beta/Domain', '/src/Module/Beta', '/src/Module'] as $dir) {
            @rmdir($this->fixture . $dir);
        }
    }

    /**
     * The clause keeps a whole binding from becoming a layer, so no instance is
     * left to count the removal. The earlier layer owns those classes, so the
     * run is clean without the clause as well.
     */
    #[Test]
    public function itStaysSilentWhenTheTemplateClauseRemovedAWholeBinding(): void
    {
        $shared = $this->fixture . '/src/Shared/Domain';
        $billing = $this->fixture . '/src/Billing/Domain';
        mkdir($shared, 0o755, true);
        mkdir($billing, 0o755, true);
        $this->writeClass('Shared/Domain/Money.php', 'Sample\\Shared\\Domain', 'Money');
        $this->writeClass('Billing/Domain/Tariff.php', 'Sample\\Billing\\Domain', 'Tariff');
        $yaml = static fn(string $exclude): string => <<<YAML
            architecture:
              layers:
                - {name: shared, patterns: ['Sample\Shared\**']}
                - {name: '{module}-domain', patterns: ['Sample\{module}\Domain\**']{$exclude}}
            YAML;

        try {
            $guarded = $this->check($yaml(", exclude: {patterns: ['Sample\\Shared\\**']}"));
            $unguarded = $this->check($yaml(''));
        } finally {
            unlink($shared . '/Money.php');
            unlink($billing . '/Tariff.php');
            array_map(rmdir(...), [$shared, \dirname($shared), $billing, \dirname($billing)]);
        }

        self::assertSame([], $this->findingsOn($guarded, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
        self::assertSame(0, $guarded->getStatusCode(), $guarded->getDisplay());
        self::assertSame([], $this->findingsOn($unguarded, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME));
        self::assertSame([], $this->findingsOn($unguarded, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME));
        self::assertSame(0, $unguarded->getStatusCode(), $unguarded->getDisplay());
    }

    /**
     * Run without the Lib source, the clause has no answer about the class the
     * earlier layer owns, and no instance is left to carry that doubt. The run
     * has not shown the clause to be inert.
     */
    #[Test]
    #[TestWith(['class Money extends \Lib\Value {}', 0])]
    #[TestWith(['class Money {}', 1])]
    public function itDoesNotCallAClauseInertWhenItWentUnansweredForAnAbsorbedBinding(string $money, int $findings): void
    {
        $sources = ['Shared' => ['Money', $money], 'Billing' => ['Tariff', 'class Tariff {}']];
        foreach ($sources as $module => [$name, $body]) {
            mkdir($this->fixture . '/src/' . $module . '/Domain', 0o755, true);
            file_put_contents($this->fixture . '/src/' . $module . '/Domain/' . $name . '.php', "<?php\nnamespace Sample\\" . $module . "\\Domain;\n" . $body . "\n");
        }

        try {
            $tester = $this->check(<<<'YAML'
                architecture:
                  layers:
                    - {name: shared, patterns: ['Sample\Shared\**']}
                    - {name: '{module}-domain', patterns: ['Sample\{module}\Domain\**'], exclude: {extends: ['Lib\Entity']}}
                YAML);
        } finally {
            foreach ($sources as $module => [$name]) {
                unlink($this->fixture . '/src/' . $module . '/Domain/' . $name . '.php');
                rmdir($this->fixture . '/src/' . $module . '/Domain');
                rmdir($this->fixture . '/src/' . $module);
            }
        }

        self::assertCount($findings, $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
    }

    /**
     * The precondition of every diagnostic that reports a missing match, which
     * this one shipped without: on a run narrowed below the project's
     * production autoload roots the layer's positive criteria can match inside
     * the slice while the classes the clause was written for sit outside it.
     * Paired with {@see itReportsAnExcludeClauseThatRemovedNothingFromALayerThatMatched()},
     * the same clause on a run that covers those roots.
     */
    #[Test]
    public function itStaysSilentOnARunNarrowedBelowTheAutoloadRoots(): void
    {
        $yaml = $this->config("        patterns: ['Sample\\Controller\\NoSuchSubtree\\**']");

        self::assertSame(
            [],
            $this->findingsOn(
                $this->check($yaml, paths: ['src/Controller']),
                ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME,
            ),
        );
    }

    #[Test]
    public function itBuildsDeclarationEvidenceWhenAllOtherConsumerOptionsAreDisabled(): void
    {
        $yaml = str_replace('coverage: ignore', 'coverage: error', $this->config("        patterns: ['Sample\\Controller\\NoSuchSubtree\\**']"));
        $yaml .= "\nrules:\n  architecture.layer-violation:\n    enabled: false\n  architecture.internal-access:\n    enabled: false\n  architecture.unassigned-class:\n    enabled: false\n";
        $tester = $this->check($yaml);
        self::assertSame(2, $tester->getStatusCode());
        self::assertCount(1, $this->findingsOn($tester, ArchitectureChannels::COVERAGE_DIAGNOSTIC_NAME));
        self::assertCount(1, $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
    }

    #[Test]
    public function itKeepsTheUnassignedClassMaterialisationOnItsOwnOptionsService(): void
    {
        $yaml = $this->config("        patterns: ['Sample\\Controller\\NoSuchSubtree\\**']");
        $yaml .= "\nrules:\n  architecture.layer-violation:\n    enabled: false\n  architecture.internal-access:\n    enabled: false\n  architecture.layer-declaration:\n    enabled: false\n  architecture.unassigned-class:\n    mode: warn\n";
        $tester = $this->check($yaml);
        self::assertCount(1, $this->findingsOn($tester, ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME));
        self::assertSame([], $this->findingsOn($tester, ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME));
    }

    private function template(string $suffix): string
    {
        return <<<YAML
            architecture:
              layers:
                - name: 'domain-{module}'
                  patterns: ['Sample\\Module\\{module}\\Domain\\**']
                  exclude:
                    suffix: ['{$suffix}']
                - name: controller
                  patterns: ['Sample\\Controller\\**']
              coverage: ignore
            YAML;
    }

    private function config(string $excludePatternsLine): string
    {
        return <<<YAML
            architecture:
              layers:
                - name: controller
                  patterns: ['Sample\\Controller\\**']
                  exclude:
            {$excludePatternsLine}
              allow:
                controller: []
              coverage: ignore
            YAML;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findingsOn(CommandTester $tester, string $channel): array
    {
        return array_values(array_filter(
            $this->allFindings($tester),
            static fn(array $violation): bool => ($violation['rule'] ?? null) === $channel,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allFindings(CommandTester $tester): array
    {
        $payload = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertArrayHasKey('violations', $payload);
        $violations = $payload['violations'];
        self::assertIsList($violations);

        $all = [];
        foreach ($violations as $violation) {
            self::assertIsArray($violation);
            $all[] = $violation;
        }

        return $all;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $paths
     */
    private function check(string $yaml, array $options = [], array $paths = ['src']): CommandTester
    {
        file_put_contents($this->fixture . '/qmx.yaml', $yaml . "\n");

        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);

        $tester = new CommandTester($command);

        // The project root comes from the process working directory, exactly
        // as `--working-dir` sets it on the real binary.
        $previous = (string) getcwd();
        chdir($this->fixture);

        try {
            $tester->execute(
                [
                    'paths' => $paths,
                    '--workers' => '0',
                    '--format' => 'json',
                    '--fail-on' => 'none',
                    ...$options,
                ],
                ['capture_stderr_separately' => true],
            );
        } finally {
            chdir($previous);
        }

        return $tester;
    }

    private function writeClass(string $relativePath, string $namespace, string $class): void
    {
        file_put_contents(
            $this->fixture . '/src/' . $relativePath,
            \sprintf("<?php\n\nnamespace %s;\n\nclass %s\n{\n    public function run(): void {}\n}\n", $namespace, $class),
        );
    }
}
