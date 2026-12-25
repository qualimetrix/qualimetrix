<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Which unreached limits the command calls a guard, asked of the real rules.
 *
 * The limits come from the rules themselves, so each case goes through the rule
 * whose way of holding a boundary it is about. Every case runs both sweeps:
 * they take the reference limits from different executions.
 */
#[Group('integration')]
#[CoversClass(DirectivesCommand::class)]
final class DirectiveGuardVerdictTest extends TestCase
{
    private static ?ContainerBuilder $container = null;

    private string $directory;

    public static function tearDownAfterClass(): void
    {
        self::$container = null;
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qmx-directive-guard-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** @param array<string, string> $expected effect by `line target` */
    #[Test]
    #[DataProvider('provideReachedLimits')]
    #[DataProvider('provideUnreachedLimits')]
    public function itSeparatesGuardsFromLeftoversInBothSweeps(string $source, array $expected, string $config = '{}'): void
    {
        file_put_contents($this->directory . '/src/Fixture.php', "<?php\nnamespace App;\n" . $source);
        file_put_contents($this->directory . '/qmx.yaml', $config . "\n");

        foreach (['narrow', 'full'] as $sweep) {
            $tester = $this->audit($sweep, 'json');
            $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
            $effects = [];
            foreach ($report['directives'] as $directive) {
                $effects[$directive['line'] . ' ' . $directive['target']] = $directive['effect'];
            }
            ksort($effects);
            ksort($expected);

            self::assertSame($expected, $effects, $sweep);
            $counts = array_count_values($expected);
            self::assertSame($counts['guard'] ?? 0, $report['summary']['guard'], $sweep);
            self::assertSame($counts['inert'] ?? 0, $report['summary']['inert'], $sweep);
            self::assertSame(isset($counts['inert']) ? 2 : 0, $tester->getStatusCode(), $sweep);
        }
    }

    /** @return iterable<string, array{0: string, 1: array<string, string>, 2?: string}> */
    public static function provideUnreachedLimits(): iterable
    {
        $ccn = 'rules: {complexity.ccn: {callable: {warning: 10, error: 20}}}';
        $method = static fn(string $values): string => "final class C {\n/** @qmx-threshold complexity.ccn {$values} */\npublic function a(): int { return 1; }\n}\n";

        yield 'stricter than the setting on both boundaries' => [$method('9'), ['4 complexity.ccn' => 'guard'], $ccn];
        yield 'stricter warning alone' => [$method('warning=9'), ['4 complexity.ccn' => 'guard'], $ccn];
        yield 'stricter error alone' => [$method('error=15'), ['4 complexity.ccn' => 'guard'], $ccn];
        yield 'equal to the setting' => [$method('warning=10 error=20'), ['4 complexity.ccn' => 'inert'], $ccn];
        yield 'looser' => [$method('25'), ['4 complexity.ccn' => 'inert'], $ccn];
        yield 'one number between the boundaries' => [$method('15'), ['4 complexity.ccn' => 'inert'], $ccn];
        yield 'stricter warning beside a looser error' => [$method('warning=5 error=30'), ['4 complexity.ccn' => 'inert'], $ccn];

        yield 'type coverage, where smaller is worse' => [
            "/** @qmx-threshold design.type-coverage.return 99 */\nfinal class C {\npublic function a(): int { return 1; }\n}\n"
            . "/** @qmx-threshold design.type-coverage.return 10 */\nfinal class D {\npublic function a(): int { return 1; }\n}\n",
            ['3 design.type-coverage.return' => 'guard', '7 design.type-coverage.return' => 'inert'],
        ];

        yield 'two health limits of one class' => [
            "/**\n * @qmx-threshold health.complexity 60\n * @qmx-threshold health.typing 10\n */\nfinal class C {\npublic function a(int \$x): int { return \$x; }\n}\n",
            ['4 health.complexity' => 'guard', '5 health.typing' => 'inert'],
        ];

        $encapsulated = "{\nprivate int \$n = 0;\npublic function a(): int { return ++\$this->n; }\npublic function b(): int { return --\$this->n; }\n}\n";
        yield 'data class, two boundaries of different meaning' => [
            "/** @qmx-threshold design.data-class warning=40 error=12 */\nclass C " . $encapsulated
            . "/** @qmx-threshold design.data-class warning=40 error=5 */\nclass D " . $encapsulated,
            ['3 design.data-class' => 'guard', '9 design.data-class' => 'inert'],
        ];

        $three = "{\npublic function a(): int { return 1; }\npublic function b(): int { return 2; }\npublic function c(): int { return 3; }\n}\n";
        yield 'god class judged only with the directive' => [
            "/** @qmx-threshold design.god-class 2 */\nclass C " . $three,
            ['3 design.god-class' => 'guard'],
            'rules: {design.god-class: {min_criteria: 9}}',
        ];
        yield 'god class no longer judged because of the directive' => [
            "/** @qmx-threshold design.god-class 9 */\nclass C " . $three,
            ['3 design.god-class' => 'inert'],
        ];

        $valueObject = static fn(string $values): string => "final readonly class C {\n/** @qmx-threshold code-smell.long-parameter-list {$values} */\npublic function __construct(public int \$a, public int \$b) {}\n}\n";
        yield 'value-object constructor, stricter than its own pair and looser than the ordinary one' => [
            $valueObject('7'),
            ['4 code-smell.long-parameter-list' => 'guard'],
        ];
        yield 'value-object constructor, looser' => [$valueObject('13'), ['4 code-smell.long-parameter-list' => 'inert']];

        yield 'a subject the rule does not admit, options read inside the gate' => [
            "/** @qmx-threshold cohesion.lcom 1 */\nfinal readonly class C {\npublic function a(): int { return 1; }\npublic function b(): int { return 1; }\npublic function c(): int { return 1; }\n}\n",
            ['3 cohesion.lcom' => 'inert'],
            'rules: {cohesion.lcom: {exclude_readonly: true}}',
        ];
        yield 'a subject the rule does not admit, options read before the gate' => [
            "final class C {\n/** @qmx-threshold maintainability.mi 90 */\npublic function a(): int { return 1; }\n}\n",
            ['4 maintainability.mi' => 'inert'],
        ];

        $pair = static fn(string $class, string $method, string $others = ''): string => "/** @qmx-threshold code-smell.long-parameter-list {$class} */\nfinal class C {\n/** @qmx-threshold code-smell.long-parameter-list {$method} */\npublic function a(int \$x): int { return \$x; }\n{$others}}\n";
        yield 'a method below a looser class limit' => [
            $pair('5', '3'),
            ['3 code-smell.long-parameter-list' => 'inert', '5 code-smell.long-parameter-list' => 'guard'],
            'rules: {code-smell.long-parameter-list: {warning: 6, error: 8}}',
        ];
        yield 'a method above a stricter class limit' => [
            $pair('3', '4', "public function b(int \$x): int { return \$x; }\n"),
            ['3 code-smell.long-parameter-list' => 'guard', '5 code-smell.long-parameter-list' => 'inert'],
        ];
        yield 'a method repeating its class' => [
            $pair('3', '3'),
            ['3 code-smell.long-parameter-list' => 'inert', '5 code-smell.long-parameter-list' => 'inert'],
        ];

        yield 'two rules of one class' => [
            "/**\n * @qmx-threshold complexity.wmc 5\n * @qmx-threshold size.method-count 90\n */\nfinal class C {\npublic function a(): int { return 1; }\n}\n",
            ['4 complexity.wmc' => 'guard', '5 size.method-count' => 'inert'],
        ];
    }

    /**
     * The severity a value has reached, against the boundary made stricter, in
     * both directions of worse.
     *
     * @return iterable<string, array{0: string, 1: array<string, string>, 2?: string}>
     */
    public static function provideReachedLimits(): iterable
    {
        $rising = static function (int $value, string $limit, string $effect): array {
            $parameters = implode(', ', array_map(static fn(int $i): string => "int \$p{$i}", range(1, $value)));

            return [
                "final class C {\n/** @qmx-threshold code-smell.long-parameter-list {$limit} */\npublic function a({$parameters}): void {}\n}\n",
                ['4 code-smell.long-parameter-list' => $effect],
                'rules: {code-smell.long-parameter-list: {warning: 4, error: 8}}',
            ];
        };
        $falling = static function (int $typedOfFour, string $limit, string $effect): array {
            $methods = implode("\n", array_map(
                static fn(int $i): string => "public function m{$i}()" . ($i <= $typedOfFour ? ': int' : '') . ' { return 1; }',
                range(1, 4),
            ));

            return [
                "/** @qmx-threshold design.type-coverage.return {$limit} */\nfinal class C {\n{$methods}\n}\n",
                ['3 design.type-coverage.return' => $effect],
                'rules: {design.type-coverage.return: {warning: 80, error: 50}}',
            ];
        };

        yield 'rising, no finding, warning' => $rising(2, 'warning=3', 'guard');
        yield 'rising, no finding, error' => $rising(2, 'error=5', 'guard');
        yield 'rising, warning, warning' => $rising(5, 'warning=3', 'overrun');
        yield 'rising, warning, error not reached' => $rising(5, 'error=7', 'guard');
        yield 'rising, warning, error reached' => $rising(5, 'error=5', 'effective');
        yield 'rising, error, warning the finding does not name' => $rising(9, 'warning=3', 'overrun');
        yield 'rising, error, error' => $rising(9, 'error=7', 'overrun');
        yield 'rising, error, both' => $rising(9, '3', 'overrun');

        yield 'falling, no finding, warning' => $falling(4, 'warning=90', 'guard');
        yield 'falling, no finding, error' => $falling(4, 'error=60', 'guard');
        yield 'falling, warning, warning' => $falling(3, 'warning=90', 'overrun');
        yield 'falling, warning, error not reached' => $falling(3, 'error=60', 'guard');
        yield 'falling, warning, error reached' => $falling(3, 'error=76', 'effective');
        yield 'falling, error, warning the finding does not name' => $falling(1, 'warning=90', 'overrun');
        yield 'falling, error, error' => $falling(1, 'error=60', 'overrun');
        yield 'falling, error, both' => $falling(1, '90', 'overrun');

        // The class leaves `error` to the configuration, which puts it below
        // its own warning. An error then no longer implies a passed warning.
        $above = static fn(string $parameters, string $effect): array => [
            "/** @qmx-threshold code-smell.long-parameter-list warning=8 */\nfinal class C {\n/** @qmx-threshold code-smell.long-parameter-list warning=5 */\npublic function a({$parameters}): void {}\n}\n",
            ['3 code-smell.long-parameter-list' => 'inert', '5 code-smell.long-parameter-list' => $effect],
            'rules: {code-smell.long-parameter-list: {warning: 2, error: 3}}',
        ];
        yield 'warning above error, not reached' => $above('int $a, int $b, int $c, int $d', 'guard');
        yield 'warning above error, reached' => $above('int $a, int $b, int $c, int $d, int $e, int $f', 'overrun');

        yield 'a boundary printed in the message only' => [
            "/** @qmx-threshold design.data-class warning=60 */\nclass C {\nprivate int \$a = 0;\nprivate int \$b = 0;\npublic function getA(): int { return \$this->a; }\npublic function getB(): int { return \$this->b; }\n}\n",
            ['3 design.data-class' => 'overrun'],
        ];
    }

    #[Test]
    public function itStatesFactsAboutADirectiveBesideItsNeighbour(): void
    {
        file_put_contents($this->directory . '/qmx.yaml', "rules: {code-smell.long-parameter-list: {warning: 4, error: 6}}\n");
        file_put_contents($this->directory . '/src/Fixture.php', <<<'PHP'
            <?php
            /** @qmx-threshold code-smell.long-parameter-list 3 */
            final class HoldsAnotherMethod {
                /** @qmx-threshold code-smell.long-parameter-list 3 */
                public function a(int $x): void {}
                public function b(int $x, int $y, int $z): void {}
            }
            /** @qmx-threshold code-smell.long-parameter-list warning=3 error=8 */
            final class PartialOverPair {
                /** @qmx-threshold code-smell.long-parameter-list warning=4 */
                public function a(int $x): void {}
            }
            /** @qmx-threshold code-smell.long-parameter-list warning=3 error=5 */
            final class StricterPartialOverPair {
                /** @qmx-threshold code-smell.long-parameter-list warning=2 */
                public function a(int $x): void {}
            }
            /** @qmx-threshold code-smell.long-parameter-list warning=3 */
            final class PartialOverPartial {
                /** @qmx-threshold code-smell.long-parameter-list warning=3 */
                public function a(int $x): void {}
            }
            PHP);

        $lines = explode("\n", $this->audit('narrow', 'text')->getDisplay());
        $sentence = static function (int $line) use ($lines): string {
            $site = array_search("  src/Fixture.php:{$line}  @qmx-threshold code-smell.long-parameter-list", $lines, true);
            self::assertIsInt($site);

            return trim($lines[$site + 1]);
        };
        $repeats = static fn(int $line): string => "inert: it repeats the limit from src/Fixture.php:{$line} and adds nothing here. If both are inert, remove one and run the audit again.";
        $looser = static fn(string $axis): string => "inert: stricter than the limit in force without it, but looser on the {$axis} boundary; no finding moved.";

        self::assertStringStartsWith('effective:', $sentence(2));
        self::assertSame($repeats(2), $sentence(4));
        self::assertSame($looser('warning'), $sentence(10));
        self::assertSame($looser('error'), $sentence(15));
        self::assertSame($repeats(20), $sentence(18));
        self::assertSame($repeats(18), $sentence(20));
    }

    #[Test]
    public function itTellsTheAuthorWhyALimitIsNotAGuard(): void
    {
        file_put_contents($this->directory . '/qmx.yaml', "{}\n");
        file_put_contents($this->directory . '/src/Fixture.php', <<<'PHP'
            <?php
            /** @qmx-threshold code-smell.long-parameter-list 3 */
            final class Repeated {
                /** @qmx-threshold code-smell.long-parameter-list 3 */
                public function a(int $x): int { return $x; }
            }
            final class Methods {
                /** @qmx-threshold complexity.ccn 15 */
                public function mixed(): int { return 1; }
                /** @qmx-threshold complexity.ccn 25 */
                public function looser(): int { return 1; }
                /** @qmx-threshold complexity.ccn 9 */
                public function guard(): int { return 1; }
            }
            /** @qmx-threshold health.typing 60 */
            final class Health { public function a(int $x): int { return $x; } }
            PHP);

        $text = $this->audit('narrow', 'text')->getDisplay();

        self::assertStringContainsString('inert: looser than the limit in force without it, and no finding needs it.', $text);
        self::assertStringContainsString('guard: stricter than the limit in force without it, and not reached.', $text);
        self::assertStringContainsString('1 guard, 5 inert', $text);
        self::assertSame(2, substr_count($text, 'but looser on the warning boundary; no finding moved.'));
        self::assertStringNotContainsString('Write only', $text);
    }

    private function audit(string $sweep, string $format): CommandTester
    {
        $container = self::$container ??= (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        $command = $container->get(DirectivesCommand::class);
        if (!$manifest instanceof ManifestSnapshotControlInterface || !$command instanceof DirectivesCommand) {
            throw new LogicException('The container does not provide the directive audit.');
        }
        $manifest->beginInvocation();

        $tester = new CommandTester($command);
        $previous = getcwd();
        self::assertNotFalse($previous);
        chdir($this->directory);
        try {
            $tester->execute(
                ['paths' => ['src'], '--config' => 'qmx.yaml', '--sweep' => $sweep, '--format' => $format, '--workers' => '0', '--no-cache' => true],
                ['capture_stderr_separately' => true],
            );
        } finally {
            chdir($previous);
        }
        self::assertNotSame('', $tester->getDisplay(), $tester->getErrorOutput());

        return $tester;
    }
}
