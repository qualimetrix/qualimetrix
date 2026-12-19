<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboRule;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Which namespaces `coupling.cbo` judges must not depend on what else the run
 * holds; the value judged, like any coupling measure, counts the dependencies
 * the run analysed. `App\Svc` declares three classes coupled to fifteen
 * namespaces and has one sub-namespace, `App\Svc\Exception`, holding a single
 * class. Whether the sub-namespace is in the run decides whether `App\Svc` is
 * a region of one namespace or of two; the coupling of the classes `App\Svc`
 * declares is the same either way, and so is the finding. A class outside the
 * run that depends on `App\Svc` is a dependency the run never read.
 */
#[CoversClass(CboRule::class)]
final class NamespaceCboScopeIntegrationTest extends TestCase
{
    private const array FILES = ['Svc/S1.php', 'Svc/S2.php', 'Svc/S3.php', 'Svc/Exception/Oops.php', 'Svc/Handler/H.php'];
    private const array OPT_IN = ['--rule-opt' => ['coupling.cbo:namespace.enabled=true']];

    private string $fixture = '';

    protected function setUp(): void
    {
        $this->fixture = sys_get_temp_dir() . '/qmx-namespace-cbo-scope-' . bin2hex(random_bytes(6));
        mkdir($this->fixture . '/src/Svc/Exception', 0o755, true);

        file_put_contents(
            $this->fixture . '/composer.json',
            json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], \JSON_THROW_ON_ERROR),
        );

        $parameters = '';
        for ($i = 1; $i <= 15; $i++) {
            $parameters .= \sprintf("    public function use%d(\\Dep%d\\X \$x): void {}\n", $i, $i);
        }
        foreach ([1, 2, 3] as $i) {
            file_put_contents(
                $this->fixture . \sprintf('/src/Svc/S%d.php', $i),
                \sprintf("<?php\n\nnamespace App\\Svc;\n\nclass S%d\n{\n%s    public function fail(): void\n    {\n        throw new Exception\\Oops();\n    }\n}\n", $i, $parameters),
            );
        }
        file_put_contents(
            $this->fixture . '/src/Svc/Exception/Oops.php',
            "<?php\n\nnamespace App\\Svc\\Exception;\n\nclass Oops extends \\RuntimeException {}\n",
        );
    }

    protected function tearDown(): void
    {
        foreach (self::FILES as $file) {
            @unlink($this->fixture . '/src/' . $file);
        }
        @unlink($this->fixture . '/composer.json');
        @unlink($this->fixture . '/qmx.yaml');

        foreach (['/src/Svc/Exception', '/src/Svc/Handler', '/src/Svc', '/src', ''] as $dir) {
            @rmdir($this->fixture . $dir);
        }
    }

    #[Test]
    public function itMeasuresBothNamespaceScopesByDefaultButJudgesOnlyClasses(): void
    {
        $report = $this->check();
        self::assertSame([], self::namespaceFindings($report));
        self::assertSame(['App\Svc\S1' => 16.0, 'App\Svc\S2' => 16.0, 'App\Svc\S3' => 16.0], self::cboFindings($report, true));

        $metrics = $this->execute(['src'], ['--format' => 'metrics']);
        self::assertIsList($metrics['symbols']);
        $byName = array_column($metrics['symbols'], 'metrics', 'name');
        self::assertSame(15, $byName['App\Svc']['coupling.cbo']);
        self::assertSame(16, $byName['App\Svc']['coupling.cbo-own']);
    }

    #[Test]
    #[TestWith(['namespace.min-class-count=3'])]
    #[TestWith(['namespace.min_class_count=3'])]
    #[TestWith(['namespace.minClassCount=3'])]
    #[TestWith(['namespace.threshold=14'])]
    #[TestWith(['threshold=14'])]
    public function itAllowsExactNamespaceSelectionWithAnExplicitOption(string $option): void
    {
        $report = $this->check(options: [
            '--only-rule' => ['coupling.cbo:namespace'],
            '--rule-opt' => ['coupling.cbo:' . $option],
        ]);
        self::assertSame(['App\Svc' => 16.0], self::namespaceFindings($report));
        self::assertCount(1, $report['violations']);
    }

    #[Test]
    #[TestWith(['--cbo-ns-warning', '14'])]
    #[TestWith(['--cbo-ns-error', '20'])]
    public function itRecognizesNamespaceAliasesEvenAtTheDefaultBoundary(string $alias, string $value): void
    {
        $report = $this->check(options: [$alias => $value]);
        self::assertSame(['App\Svc' => 16.0], self::namespaceFindings($report));
    }

    #[Test]
    public function itKeepsAnInheritedNamespaceDisableWhenTheCliSetsABand(): void
    {
        file_put_contents($this->fixture . '/qmx.yaml', "rules:\n  coupling.cbo:\n    namespace:\n      enabled: false\n");
        $report = $this->check(options: ['--rule-opt' => ['coupling.cbo:namespace.warning=14']]);
        self::assertSame([], self::namespaceFindings($report));
        self::assertCount(3, self::cboFindings($report, true));
    }

    #[Test]
    public function itRefusesAnInactiveExactNamespaceFilterEvenBesideALiveRule(): void
    {
        $only = ['coupling.cbo:namespace'];
        $empty = $this->execute(['src'], ['--only-rule' => $only], 3);
        self::assertStringContainsString('Rule selection is empty', $empty['error']);
        $mixed = $this->execute(['src'], ['--only-rule' => [...$only, 'complexity.ccn']], 3);
        self::assertStringContainsString('Filter selector "coupling.cbo:namespace" selects nothing that can report', $mixed['error']);
    }

    #[Test]
    public function itReportsTheCliFilterWhenOnlyNamespaceCboIsInactiveByDefault(): void
    {
        $report = $this->execute(['src'], ['--format' => 'suppressed', '--only-rule' => ['complexity.ccn']]);
        self::assertIsList($report['notRun']);
        $records = array_column($report['notRun'], null, 'producer');
        self::assertSame([
            'producer' => CboRule::NAME,
            'reason' => 'filtered',
            'statement' => '--only-rule=[complexity.ccn]',
            'layer' => 'option --only-rule',
        ], $records[CboRule::NAME]);
        self::assertArrayNotHasKey('complexity.ccn', $records);
    }

    #[Test]
    public function itDoesNotActivateNamespaceCboThroughAWildcard(): void
    {
        $options = ['--only-rule' => ['coupling.*:namespace']];
        self::assertSame([], self::namespaceFindings($this->check(options: $options)));
        self::assertSame(['App\Svc' => 16.0], self::namespaceFindings($this->check(options: $options + self::OPT_IN)));
    }

    #[Test]
    public function itDisablesOnlyTheSelectedNamespaceLevelAfterOptIn(): void
    {
        $report = $this->check(options: self::OPT_IN + ['--disable-rule' => ['coupling.cbo:namespace']]);
        self::assertSame([], self::namespaceFindings($report));
        self::assertCount(3, self::cboFindings($report, true));
    }

    #[Test]
    #[TestWith(['strict,ci', 3])]
    #[TestWith(['legacy', 0])]
    public function itAppliesPresetBandsOnlyToClasses(string $preset, int $classes): void
    {
        $options = ['--preset' => [$preset]];
        $report = $this->check(options: $options);
        self::assertSame([], self::namespaceFindings($report));
        self::assertCount($classes, self::cboFindings($report, true));
        self::assertSame(array_fill(0, $classes, 'error'), array_column($report['violations'], 'severity'));

        $enabled = $this->check(options: $options + self::OPT_IN);
        self::assertSame(['App\Svc' => 16.0], self::namespaceFindings($enabled));
        self::assertSame('warning', array_column($enabled['violations'], 'severity', 'symbol')['App\Svc']);
    }

    #[Test]
    public function itUsesTheDefaultErrorBoundaryForAStrictNamespaceWarningOverride(): void
    {
        $report = $this->check(options: [
            '--preset' => ['strict'],
            '--rule-opt' => ['coupling.cbo:namespace.warning=12'],
        ]);
        self::assertSame('warning', array_column($report['violations'], 'severity', 'symbol')['App\Svc']);
    }

    #[Test]
    #[TestWith(['legacy', 'warning=25', 'error: default 20'])]
    #[TestWith(['strict', 'error=12', 'Warning: default 14'])]
    public function itValidatesOneSidedPresetOverridesEvenWhenDisabled(string $preset, string $override, string $reason): void
    {
        $option = 'coupling.cbo:namespace.' . $override;
        foreach ([[$option], [$option, 'coupling.cbo:namespace.enabled=false']] as $writes) {
            $report = $this->execute(['src'], ['--preset' => [$preset], '--rule-opt' => $writes], 3);
            self::assertStringContainsString($reason, $report['error']);
        }
    }

    #[Test]
    public function itJudgesANamespaceWithASubNamespaceOnItsOwnClasses(): void
    {
        self::assertSame(['App\Svc' => 16.0], self::namespaceFindings($this->check(options: self::OPT_IN)));
    }

    #[Test]
    public function itReachesTheSameVerdictWhenTheSubNamespaceIsLeftOutOfTheRun(): void
    {
        self::assertSame(
            self::namespaceFindings($this->check(['src'], self::OPT_IN)),
            self::namespaceFindings($this->check(['src/Svc/S1.php', 'src/Svc/S2.php', 'src/Svc/S3.php'], self::OPT_IN)),
        );
    }

    /**
     * `App\Svc\Handler\H` extends a class of `App\Svc` that does not know
     * it. Left out of the run, its dependency is never read: `App\Svc` is
     * still judged, on one namespace fewer, and the run says it was narrowed.
     */
    #[Test]
    public function itJudgesTheSameNamespaceOnFewerCouplingsWhenADependentIsLeftOutOfTheRun(): void
    {
        mkdir($this->fixture . '/src/Svc/Handler');
        file_put_contents(
            $this->fixture . '/src/Svc/Handler/H.php',
            "<?php\n\nnamespace App\\Svc\\Handler;\n\nclass H extends \\App\\Svc\\S1 {}\n",
        );

        $whole = $this->check(['src'], self::OPT_IN);
        $narrowed = $this->check(['src/Svc/S1.php', 'src/Svc/S2.php', 'src/Svc/S3.php', 'src/Svc/Exception/Oops.php'], self::OPT_IN);

        self::assertSame(['App\Svc' => 17.0], self::namespaceFindings($whole));
        self::assertSame(['App\Svc' => 16.0], self::namespaceFindings($narrowed));
        self::assertSame('covered', $whole['projectScope']['state'] ?? null);
        self::assertSame('narrowed', $narrowed['projectScope']['state'] ?? null);
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     *
     * @return array<mixed> the JSON report
     */
    private function check(array $paths = ['src'], array $options = []): array
    {
        $payload = $this->execute($paths, $options);
        self::assertIsList($payload['violations'] ?? null);

        return $payload;
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function execute(array $paths, array $options, int $exit = 0): array
    {
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);

        $tester = new CommandTester($command);

        $previous = (string) getcwd();
        chdir($this->fixture);

        try {
            $tester->execute(
                $options + [
                    'paths' => $paths,
                    '--workers' => '0',
                    '--format' => 'json',
                    '--fail-on' => 'none',
                    '--only-rule' => [CboRule::NAME],
                    '--no-cache' => true,
                ],
                ['capture_stderr_separately' => true],
            );
        } finally {
            chdir($previous);
        }

        self::assertSame($exit, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        $payload = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<string, float> the namespace-level findings, by namespace, with the value judged
     */
    private static function namespaceFindings(array $payload): array
    {
        return self::cboFindings($payload, false);
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<string, float>
     */
    private static function cboFindings(array $payload, bool $classes): array
    {
        self::assertIsList($payload['violations'] ?? null);

        $findings = [];
        foreach ($payload['violations'] as $violation) {
            self::assertIsArray($violation);
            if ($violation['rule'] !== CboRule::NAME || str_starts_with((string) $violation['subject'], 'declaration:') !== $classes) {
                continue;
            }
            $findings[(string) $violation['symbol']] = (float) $violation['metricValue'];
        }

        ksort($findings);

        return $findings;
    }
}
