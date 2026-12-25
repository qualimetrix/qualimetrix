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

        self::assertStringContainsString('inert: src/Fixture.php:4 sets the same limit on the same subject. One of the two should go.', $text);
        self::assertStringContainsString('inert: src/Fixture.php:2 sets the same limit on the same subject. One of the two should go.', $text);
        self::assertStringContainsString('inert: looser than the limit in force without it, and no finding needs it.', $text);
        self::assertStringContainsString('guard: stricter than the limit in force without it, and not reached.', $text);
        self::assertStringContainsString('1 guard, 5 inert', $text);
        self::assertSame(2, substr_count($text, 'on one boundary and looser on another'));
        // The validator of health limits refuses a single boundary, so only
        // the complexity directive gets the advice.
        self::assertSame(1, substr_count($text, 'Write only '));
        self::assertStringContainsString('Write only error=15 to keep the stricter boundary as a guard.', $text);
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
