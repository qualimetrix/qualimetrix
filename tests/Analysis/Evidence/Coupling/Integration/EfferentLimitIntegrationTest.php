<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentRule;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A class that many others use is accepted; a class that starts to use many
 * others is not. `App\Access\Guard` is the popular one, `App\Lib` holds what
 * it may come to depend on.
 */
#[CoversClass(EfferentRule::class)]
final class EfferentLimitIntegrationTest extends TestCase
{
    private const string CONFIG_OUTGOING_ONLY = <<<'YAML'
        rules:
          coupling.cbo: { class: { enabled: false }, namespace: { threshold: 100 } }
          coupling.ce: { class: { warning: 4, error: 6 } }
        only_rules: [coupling.cbo, coupling.ce]
        YAML;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = TempDirectory::create('qmx-efferent-');
        $this->write('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        for ($i = 1; $i <= 8; $i++) {
            $this->write("src/Lib/L{$i}.php", "<?php\n\nnamespace App\\Lib;\n\nclass L{$i} {}\n");
        }
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itAcceptsPopularityAndRefusesGrowingOutgoingDependencies(): void
    {
        $this->write('qmx.yaml', self::CONFIG_OUTGOING_ONLY);
        $this->guard(3);
        $this->readers(30);
        self::assertSame([], $this->findings(Command::SUCCESS));

        $this->guard(6);
        $finding = $this->findings(2)['coupling.ce App\Access\Guard'];
        self::assertSame(['error', 6, 6], [$finding['severity'], $finding['metricValue'], $finding['threshold']]);
        self::assertSame('Class depends on 6 classes (Ce: 6, threshold: 6)', $finding['message']);
        self::assertSame('The graph groups declarations by class name. Top dependencies: L1, L2, L3, L4, L5.', $finding['recommendation']);
    }

    #[Test]
    public function itReportsTheSameGraphForTwoDeclarationsWithDifferentOutgoingTargets(): void
    {
        $this->write('qmx.yaml', <<<'YAML'
            coupling:
              framework-namespaces: [{subtree: Vendor}]
            rules:
              coupling.cbo: { scope: application, class: { warning: 1, error: 5 } }
              coupling.ce: { class: { warning: 2, error: 5 } }
            only_rules: [coupling.cbo, coupling.ce]
            YAML);
        $this->guard(1);
        $this->write('src/Other.php', '<?php namespace App\Access; class Guard { public \Vendor\Base $base; }');
        $payload = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--workers' => '0', '--no-cache' => true], Command::SUCCESS);
        self::assertIsList($payload['violations']);
        $rows = array_filter($payload['violations'], static fn(array $row): bool => $row['symbol'] === 'App\Access\Guard');
        self::assertEqualsCanonicalizing(['coupling.ce', 'coupling.ce', 'coupling.cbo', 'coupling.cbo'], array_column($rows, 'channel'));
        foreach ($rows as $row) {
            if ($row['channel'] === 'coupling.ce') {
                self::assertSame('Class depends on 2 classes (Ce: 2, threshold: 2)', $row['message']);
                self::assertStringStartsWith('The graph groups declarations by class name.', $row['recommendation']);
            } else {
                self::assertSame('CBO_APP: 1 distinct class (threshold: 1), framework excluded; unfiltered graph for this class name: 0 incoming (Ca), 2 outgoing (Ce), 1 outgoing framework target', $row['message']);
                self::assertStringStartsWith('Unfiltered graph. Top dependencies:', $row['recommendation']);
            }
            self::assertStringContainsString('Base', $row['recommendation']);
            self::assertStringContainsString('L1', $row['recommendation']);
        }
    }

    #[Test]
    public function itCapsOnePopularClassMoreStrictlyThanTheRest(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.cbo: { class: { warning: 10, error: 10 } }\n  coupling.ce: { class: { threshold: 20 } }\nonly_rules: [coupling.cbo, coupling.ce]\n");
        $this->readers(30);
        $docblock = "/**\n * @qmx-ignore coupling.cbo -- every controller asks it\n * @qmx-threshold coupling.ce 6 -- it must stay a leaf\n */\n";

        $this->guard(5, $docblock);
        self::assertSame([], $this->findings(Command::SUCCESS));

        $this->guard(6, $docblock);
        self::assertSame(['coupling.ce App\Access\Guard'], array_keys($this->findings(2)));
    }

    #[Test]
    public function itKeepsTheCeilingOfEachDirectionApartInTheBaseline(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.cbo: { class: { warning: 5, error: 90 } }\n  coupling.ce: { class: { warning: 5, error: 90 } }\nonly_rules: [coupling.cbo, coupling.ce]\n");
        $this->guard(5);
        $this->readers(3);
        $this->qmx(BaselineGenerateCommand::class, ['baseline' => 'baseline.json', 'paths' => ['src']], Command::SUCCESS);

        // One reader fewer, one dependency more: the sum stays, the outgoing part grows.
        $this->guard(6);
        unlink($this->root . '/src/Reader/R3.php');
        $findings = $this->findings(2, ['--baseline' => 'baseline.json']);

        self::assertSame(['coupling.ce App\Access\Guard'], array_keys(array_filter(
            $findings,
            static fn(array $finding): bool => $finding['severity'] === 'error',
        )));
    }

    #[Test]
    public function itJudgesANamespaceOnClassesSoThatSplittingANeighbourChangesNothing(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce: { namespace: { warning: 4, error: 6 } }\nonly_rules: [coupling.ce]\n");
        $this->guard(4);
        $before = $this->findings(Command::SUCCESS);
        self::assertSame('Namespace depends on 4 classes outside it (Ce: 4, threshold: 4)', $before['coupling.ce App\Access']['message']);
        self::assertSame('Only declarations in this namespace contribute. Subnamespaces count as outside.', $before['coupling.ce App\Access']['recommendation']);

        for ($i = 1; $i <= 4; $i++) {
            unlink($this->root . "/src/Lib/L{$i}.php");
            $this->write("src/Lib/P{$i}/L{$i}.php", "<?php\n\nnamespace App\\Lib\\P{$i};\n\nclass L{$i} {}\n");
        }
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\nclass Guard { public function f(\\App\\Lib\\P1\\L1 \$a, \\App\\Lib\\P2\\L2 \$b, \\App\\Lib\\P3\\L3 \$c, \\App\\Lib\\P4\\L4 \$d): void {} }\n");
        self::assertSame($before, $this->findings(Command::SUCCESS));
    }

    #[Test]
    public function itKeepsTheOtherLevelOnWhenAnUpperLayerWritesOneLimit(): void
    {
        $this->write('base.yaml', "rules:\n  coupling.ce: { enabled: true }\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\nrules:\n  coupling.ce: { class: { threshold: 100 } }\nonly_rules: [coupling.ce]\n");
        $parameters = implode(', ', array_map(static fn(int $i): string => "\\Vendor\\V{$i} \$v{$i}", range(1, 40)));
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\nclass Guard { public function f({$parameters}): void {} }\n");

        self::assertSame(['coupling.ce App\Access'], array_keys($this->findings(Command::SUCCESS)));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $expected
     */
    #[Test]
    #[TestWith(['disabled_rules: [coupling.ce]', [], []])]
    #[TestWith(['', ['--disable-rule' => ['coupling.ce']], []])]
    #[TestWith(['', ['--disable-rule' => ['coupling.ce:namespace']], ['coupling.ce App\\Access\\Guard']])]
    #[TestWith(['', ['--rule-opt' => ['coupling.ce:enabled=false']], []])]
    #[TestWith(['', [], ['coupling.ce App\\Access\\Guard', 'coupling.ce App\\Access']])]
    public function itLetsAnUpperLayerSwitchOffWhatALowerOneSwitchedOn(string $upper, array $options, array $expected): void
    {
        $this->write('base.yaml', "rules:\n  coupling.ce: { enabled: true, class: { threshold: 3 }, namespace: { threshold: 3 } }\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n{$upper}\n");
        $this->guard(3);

        self::assertSame($expected, self::efferent($this->findings(null, $options)));
    }

    /**
     * @param list<string> $ruleOptions
     * @param list<string> $expected
     */
    #[Test]
    #[TestWith([['coupling.ce:enabled=true'], 'coupling.ce', ['coupling.ce App\\Access\\Guard', 'coupling.ce App\\Access']])]
    #[TestWith([['coupling.ce:enabled=true'], 'coupling.ce:namespace', ['coupling.ce App\\Access']])]
    #[TestWith([['coupling.ce:namespace.threshold=40'], 'coupling.ce:namespace', ['coupling.ce App\\Access']])]
    #[TestWith([['coupling.ce:class.warning=15'], 'coupling.ce', ['coupling.ce App\\Access\\Guard']])]
    public function itIsSwitchedOnAndSelectedByLevelFromTheCommandLine(array $ruleOptions, string $only, array $expected): void
    {
        $parameters = implode(', ', array_map(static fn(int $i): string => "\\Vendor\\V{$i} \$v{$i}", range(1, 40)));
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\nclass Guard { public function f({$parameters}): void {} }\n");

        self::assertSame($expected, array_keys($this->findings(null, ['--rule-opt' => $ruleOptions, '--only-rule' => [$only]])));
    }

    #[Test]
    public function itRefusesToSelectALevelNothingSwitchedOn(): void
    {
        $input = ['paths' => ['src'], '--format' => 'json', '--only-rule' => ['coupling.ce:namespace'], '--rule-opt' => ['coupling.ce:class.threshold=3']];
        $error = $this->qmx(CheckCommand::class, $input, 3)['error'];

        self::assertIsString($error);
        self::assertStringContainsString('level namespace of "coupling.ce" is inactive by default', $error);
    }

    /** A cap below the configured limit guards the class, and the audit says so. */
    #[Test]
    public function itCallsAStricterInlineCapAGuardUnlessTheRuleIsLeftOut(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce: { class: { threshold: 20 } }\n");
        $this->guard(5, "/**\n * @qmx-threshold coupling.ce 6 -- it must stay a leaf\n */\n");
        $audit = fn(array $options, int $exit): array => array_column(
            (array) $this->qmx(DirectivesCommand::class, $options + ['paths' => ['src'], '--format' => 'json'], $exit)['directives'],
            'effect',
        );

        self::assertSame(['guard'], $audit([], 0));
        self::assertSame(['unmeasured'], $audit(['--disable-rule' => ['coupling.ce']], 0));
    }

    #[Test]
    #[TestWith(['warning'])]
    #[TestWith(['error'])]
    #[TestWith(['threshold'])]
    public function itRefusesALimitWithoutALevelAndNamesTheLevels(string $key): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce: { {$key}: 20 }\n");
        $error = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 3)['error'];
        self::assertIsString($error);
        self::assertStringContainsString("\"rules.coupling.ce.{$key}\"", $error);
        self::assertStringContainsString('Accepted keys: class, namespace, enabled', $error);

        unlink($this->root . '/qmx.yaml');
        $error = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--rule-opt' => ["coupling.ce:{$key}=20"]], 3)['error'];
        self::assertIsString($error);
        self::assertStringContainsString('Options here: class, enabled, namespace', $error);
    }

    #[Test]
    public function itStaysSilentUntilItIsAskedFor(): void
    {
        $this->guard(8);
        $this->write('qmx.yaml', "disabled_rules: [coupling.instability]\n");

        self::assertSame([], self::efferent($this->findings(null)));
    }

    /**
     * @param array<string, array<string, mixed>> $findings
     *
     * @return list<string>
     */
    private static function efferent(array $findings): array
    {
        return array_values(array_filter(array_keys($findings), static fn(string $key): bool => str_starts_with($key, 'coupling.ce ')));
    }

    private function guard(int $dependencies, string $docblock = ''): void
    {
        $parameters = implode(', ', array_map(static fn(int $i): string => "\\App\\Lib\\L{$i} \$l{$i}", range(1, $dependencies)));
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\n{$docblock}class Guard { public function f({$parameters}): void {} }\n");
    }

    private function readers(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->write("src/Reader/R{$i}.php", "<?php\n\nnamespace App\\Reader;\n\nclass R{$i} { public function f(\\App\\Access\\Guard \$guard): void {} }\n");
        }
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o755, true);
        }
        file_put_contents($file, $content);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, array<string, mixed>> findings by channel and symbol
     */
    private function findings(?int $exit, array $options = []): array
    {
        $payload = $this->qmx(CheckCommand::class, $options + ['paths' => ['src'], '--format' => 'json', '--workers' => '0', '--no-cache' => true], $exit);
        self::assertIsList($payload['violations'] ?? null);
        $findings = [];
        foreach ($payload['violations'] as $violation) {
            self::assertIsArray($violation);
            $findings[$violation['channel'] . ' ' . $violation['symbol']] = $violation;
        }

        return $findings;
    }

    /**
     * @param class-string<Command> $command
     * @param array<string, mixed> $input
     *
     * @return array<mixed>
     */
    private function qmx(string $command, array $input, ?int $exit): array
    {
        $service = (new ContainerFactory())->create()->get($command);
        self::assertInstanceOf(Command::class, $service);
        $tester = new CommandTester($service);
        $previous = (string) getcwd();
        chdir($this->root);
        try {
            $tester->execute($input, ['capture_stderr_separately' => true]);
        } finally {
            chdir($previous);
        }
        if ($exit !== null) {
            self::assertSame($exit, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        }

        return ($input['--format'] ?? null) === 'json' ? (array) json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR) : [];
    }
}
