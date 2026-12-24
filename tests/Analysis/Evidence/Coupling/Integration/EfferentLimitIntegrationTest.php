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
        self::assertStringStartsWith('Top dependencies: L1, L2', (string) $finding['recommendation']);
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

        self::assertSame([], array_filter(array_keys($this->findings(null)), static fn(string $key): bool => str_starts_with($key, 'coupling.ce ')));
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
