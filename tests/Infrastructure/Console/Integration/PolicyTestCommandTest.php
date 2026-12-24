<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseBuilder;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\HypotheticalPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\PolicyExpectations;
use Qualimetrix\Analysis\Run\ArchitectureJudgement\ArchitectureJudgement;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\PolicyTest\ObjectionWeight;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyNotices;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestCommand;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestPresenter;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestReport;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(PolicyTestCommand::class)]
#[CoversClass(PolicyTestReport::class)]
#[CoversClass(PolicyTestPresenter::class)]
#[CoversClass(PolicyNotices::class)]
#[CoversClass(ObjectionWeight::class)]
#[CoversClass(ArchitectureJudgement::class)]
#[CoversClass(PolicyExpectations::class)]
#[CoversClass(CaseBuilder::class)]
#[CoversClass(HypotheticalPolicy::class)]
final class PolicyTestCommandTest extends TestCase
{
    private const string VIOLATION = 'architecture.layer-violation';

    private string $cwd;
    private Application $app;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $root = \constant('QMX_TEST_PROCESS_ROOT') . '/policy-test-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($root . '/src', 0o700, true));
        self::assertTrue(mkdir($root . '/vendor/composer', 0o700, true));
        self::assertTrue(mkdir($root . '/vendor/acme/log', 0o700, true));
        self::assertTrue(chdir($root));
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents('vendor/composer/installed.json', '{"packages":[{"install-path":"../acme/log","autoload":{"psr-4":{"Acme\\\\Log\\\\":""}}}]}');
        file_put_contents('vendor/acme/log/Logger.php', '<?php namespace Acme\Log; interface Logger {}');
        file_put_contents('vendor/acme/log/BaseLogger.php', '<?php namespace Acme\Log; abstract class BaseLogger implements Logger {}');
        file_put_contents('vendor/acme/log/FileLogger.php', '<?php namespace Acme\Log; class FileLogger extends BaseLogger {}');
        $this->configure();
        $this->app = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
    }

    /** Both doors have to say the same about the same classes, kind by kind and rule by rule. */
    #[Test]
    public function itAnswersAsCheckDoes(): void
    {
        $this->configure();
        $entries = [];
        foreach ([
            ['Billing\Api\A%s', 'Billing\Domain\T%s'],
            ['Billing\Domain\D%s', 'Billing\Api\T%s'],
            ['Billing\Domain\O%s', 'Orders\Domain\T%s'],
            ['Billing\Domain\P%s', 'Orders\Port\T%s'],
        ] as [$source, $target]) {
            foreach (DependencyType::cases() as $kind) {
                $entries[] = $this->plant([\sprintf($source, ucfirst($kind->value)), \sprintf($target, ucfirst($kind->value))], $kind);
            }
        }
        // Each route has contexts of its own: one tree must not close another route.
        $entries[] = $this->plant(['Billing\Domain\Start', 'Glue\Middle', 'Stock\Domain\End'], DependencyType::New_);
        $entries[] = $this->plant(['Left\Domain\Start', 'Right\Domain\Middle', 'Left\Domain\End'], DependencyType::New_);
        $this->declare('Lost\Lonely', '');
        $entries[] = ['class' => 'App\Lost\Lonely'];

        $answers = [];
        foreach ($this->json(2, 'check', '--no-snapshot', '--all', '--only-rule=architecture.*')['violations'] as $violation) {
            if ($violation['edge'] === null) {
                self::assertStringContainsString('App\Lost\Lonely', $violation['recommendation']);
                $answers['App\Lost\Lonely'][$violation['view']] = $violation['channel'];
                continue;
            }
            self::assertSame(1, preg_match('/^declaration:class:(.+)@/', $violation['subject'], $source));
            $answers[$source[1] . ' ' . $violation['edge']['type']][$violation['view']][] = $violation['channel'];
        }
        $rules = [];
        foreach ($entries as $index => $entry) {
            $expected = [];
            foreach (isset($entry['class']) ? [$entry['class']] : \array_slice(explode(' -> ', $entry['edge']), 0, -1) as $source) {
                foreach ($answers[$source . (isset($entry['kind']) ? ' ' . $entry['kind'] : '')] ?? [] as $view => $channels) {
                    foreach ((array) $channels as $channel) {
                        $expected[$view] = $channel;
                        $rules[$channel] = true;
                    }
                }
            }
            $entries[$index]['expect'] = $expected === [] ? 'allowed' : $expected;
        }
        ksort($rules);
        self::assertSame([
            'architecture.forbidden-reach', 'architecture.group-cycle', 'architecture.internal-access',
            'architecture.layer-violation', 'architecture.unassigned-class',
        ], array_keys($rules), 'The tree has to provoke every rule the command can name.');

        $report = $this->test($entries, 0);
        self::assertSame([], $report['failures']);
        self::assertSame(\count($entries), $report['judged']['cases']);
    }

    /**
     * An entry about every kind judges most of them in one graph; entries about one kind never do.
     *
     * @param array<string, mixed> $rule
     */
    #[Test]
    #[TestWith(['', ['severity' => 'error'], 'warning'], 'refusals')]
    #[TestWith(["suppress_namespaces: [{subtree: App\\Billing\\Domain}]\n", ['severity' => 'error'], 'warning'], 'root suppression')]
    #[TestWith(['', ['suppress_namespaces' => [['subtree' => 'App\Billing\Domain']]], 'warning'], 'suppression of the rule')]
    #[TestWith(['', ['severity' => 'warning'], 'error'], 'objections that fail nothing')]
    public function itAnswersForAKindTheSameInCompanyAndAlone(string $root, array $rule, string $failOn): void
    {
        $this->configure($root, [self::VIOLATION => $rule], $failOn);
        $pairs = [
            'App\Billing\Domain\A -> App\Billing\Api\B',
            'App\Billing\Api\A -> App\Stock\Domain\B',
            'App\Billing\Domain\A -> App\Orders\Domain\B',
            'App\Billing\Domain\A -> Acme\Log\FileLogger',
            'App\Lost\A -> App\Billing\Domain\B',
        ];
        $together = $alone = [];
        foreach ($pairs as $pair) {
            $together[] = ['edge' => $pair, 'expect' => ['roles' => 'allowed', 'subjects' => 'allowed']];
            foreach (DependencyType::cases() as $kind) {
                $alone[] = ['kind' => $kind->value] + $together[array_key_last($together)];
            }
        }

        $answers = self::answersByKind($this->test($together, 2)['failures']);
        self::assertSame(self::answersByKind($this->test($alone, 2)['failures']), $answers);
        self::assertGreaterThan(\count(DependencyType::cases()), \count($answers));
    }

    /**
     * @param list<array<string, mixed>> $failures
     *
     * @return list<string>
     */
    private static function answersByKind(array $failures): array
    {
        $answers = [];
        foreach ($failures as $failure) {
            foreach ($failure['kinds'] as $kind) {
                $answers[] = implode(' | ', [...$failure['classes'], $kind, $failure['view'], $failure['actual'], implode(', ', $failure['layers'])]);
            }
        }
        sort($answers);

        return $answers;
    }

    #[Test]
    public function itFollowsAMarkedReturnDirection(): void
    {
        $route = ['edge' => 'App\Left\A -> App\Right\B -> App\Left\C', 'kind' => 'new'];
        $policy = static fn(bool $marked): string => Yaml::dump(['paths' => ['src'], 'fail_on' => 'warning', 'architecture' => [
            'layers' => [['name' => 'left', 'patterns' => ['App\Left\**']], ['name' => 'right', 'patterns' => ['App\Right\**']]],
            'allow' => ['left' => ['righ*'], 'right' => [$marked ? ['target' => 'left', 'allow_cycle' => true] : 'left']],
        ]], 8);

        file_put_contents('qmx.yaml', $policy(false));
        $this->test([$route + ['expect' => 'architecture.group-cycle']], 0);

        file_put_contents('qmx.yaml', $policy(true));
        $this->test([$route + ['expect' => 'allowed']], 0);
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string> $actual
     */
    #[Test]
    #[DataProvider('unmetExpectations')]
    public function itNamesWhatThePolicyAnswersInstead(array $entry, array $actual, ?string $note = null): void
    {
        $failures = $this->test([$entry], 2)['failures'];

        self::assertSame($actual, array_column($failures, 'actual'));
        if ($note !== null) {
            self::assertStringContainsString($note, $failures[0]['note']);
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2?: string}> */
    public static function unmetExpectations(): iterable
    {
        yield 'permission of one kind' => [
            ['edge' => 'App\Billing\Api\A -> App\Stock\Domain\B', 'expect' => ['roles' => self::VIOLATION]],
            ['allowed'],
        ];
        yield 'misspelled class' => [['edge' => 'App\Biling -> App\Orders', 'kind' => 'new', 'expect' => 'allowed'], ['unassigned', 'unassigned']];
        yield 'refusal of a stated fact' => [
            [
                'edge' => 'App\Billing\Domain\A -> App\Billing\Domain\B', 'kind' => 'new',
                'given' => ['App\Billing\Domain\A' => ['implements' => 'App\Billing\Api\C']], 'expect' => ['roles' => self::VIOLATION],
            ],
            ['allowed', self::VIOLATION],
        ];
        yield 'refused step of a route' => [
            ['edge' => 'App\Billing\Domain\A -> App\Billing\Api\B -> App\Billing\Domain\C', 'kind' => 'new', 'expect' => 'allowed'],
            [self::VIOLATION],
            'A step of a route has to be permitted by itself.',
        ];
    }

    #[Test]
    public function itKeepsEntriesApart(): void
    {
        $report = $this->test([
            ['edge' => 'App\Billing\Domain\A -> App\Glue\B', 'kind' => 'new', 'expect' => ['roles' => 'unassigned', 'subjects' => 'unassigned']],
            ['edge' => 'App\Glue\B -> App\Stock\Domain\C', 'kind' => 'new', 'expect' => ['roles' => 'unassigned', 'subjects' => 'unassigned']],
            ['edge' => 'App\Left\Domain\A -> App\Right\Domain\B', 'kind' => 'new', 'expect' => 'allowed'],
            ['edge' => 'App\Right\Domain\B -> App\Left\Domain\C', 'kind' => 'new', 'expect' => 'allowed'],
        ], 0);

        self::assertSame(['expectations' => 4, 'cases' => 4], $report['judged']);
    }

    /**
     * @param array<string, array<string, string>> $given
     * @param list<string> $actual
     */
    #[Test]
    #[TestWith([['App\Billing\Thing' => []], 'billing', []], 'no facts')]
    #[TestWith([['App\Billing\Thing' => ['attributes' => 'Orm\Entity']], 'entities', []], 'attribute')]
    #[TestWith([['App\Billing\Thing' => ['member_attributes' => 'Orm\Column']], 'mapped', []], 'member attribute')]
    #[TestWith([['App\Billing\Thing' => ['implements' => 'Acme\Log\Logger']], 'loggers', []], 'interface of a package')]
    #[TestWith([['App\Billing\Thing' => ['extends' => 'Acme\Log\FileLogger']], 'loggers', []], 'ancestor two links away')]
    #[TestWith([['App\Billing\Thing' => ['extends' => 'Acme\Log\Missing']], 'billing', ['undecided']], 'unreadable ancestor')]
    #[TestWith([['App\Billing\Thing' => ['extends' => 'App\Billing\Base']], 'billing', ['undecided']], 'project ancestor without facts')]
    #[TestWith([['App\Billing\Thing' => ['extends' => 'App\Billing\Base'], 'App\Billing\Base' => []], 'billing', []], 'project ancestor with none')]
    public function itTakesFactsFromTheFileAlone(array $given, string $layer, array $actual): void
    {
        $this->configureFacts();
        // The real class says something else, and nobody asks it.
        mkdir('src/Billing');
        file_put_contents('src/Billing/Thing.php', '<?php namespace App\Billing; #[\Orm\Entity] class Thing {}');
        file_put_contents('src/Billing/Base.php', '<?php namespace App\Billing; class Base implements \Acme\Log\Logger {}');

        $report = $this->test([['class' => 'App\Billing\Thing', 'given' => $given, 'expect' => $layer]], $actual === [] ? 0 : 2);

        self::assertSame($actual, array_column($report['failures'], 'actual'));
    }

    #[Test]
    public function itLeavesALayerOpenWhileTheFactsAreUnstated(): void
    {
        $this->configureFacts();
        $report = $this->test([
            ['class' => 'App\Billing\Thing', 'expect' => 'billing'],
            ['class' => 'App\Named\Thing', 'expect' => 'named'],
            ['edge' => 'App\Named\A -> App\Billing\Middle -> App\Named\B', 'kind' => 'new', 'expect' => 'allowed'],
        ], 2);

        self::assertSame(['undecided', 'undecided'], array_column($report['failures'], 'actual'));
        self::assertSame([0, 2], array_column($report['failures'], 'entry'));
        self::assertStringContainsString("Add given: {'App\\Billing\\Thing': {...}}", $report['failures'][0]['note']);
    }

    /**
     * A package may extend a class of the project, and the search for ancestors comes back into it.
     */
    #[Test]
    #[TestWith(['class Back extends \App\Billing\Behind {}', 'Acme\Log\Logger', "{'App\\Billing\\Behind': {...}}"], 'parent')]
    #[TestWith(['class Back implements \App\Billing\Behind {}', 'Acme\Log\Logger', "{'App\\Billing\\Behind': {...}}"], 'interface')]
    #[TestWith(['class Back { use \App\Billing\Behind; }', '\Stringable', 'an ancestor of App\Billing\Thing'], 'trait')]
    public function itReadsNoClassOfTheProjectBehindAPackage(string $package, string $contract, string $missing): void
    {
        $this->configureFacts($contract);
        file_put_contents('vendor/acme/log/Back.php', '<?php namespace Acme\Log; ' . $package);
        mkdir('src/Billing');
        $entry = ['class' => 'App\Billing\Thing', 'given' => ['App\Billing\Thing' => ['extends' => 'Acme\Log\Back']], 'expect' => 'loggers'];
        foreach ([
            'class Behind {}',
            'class Behind implements \Acme\Log\Logger { public function __toString(): string { return ""; } }',
            'interface Behind extends \Acme\Log\Logger, \Stringable {}',
            'trait Behind { public function __toString(): string { return ""; } }',
            'this is not PHP',
        ] as $source) {
            file_put_contents('src/Billing/Behind.php', '<?php namespace App\Billing; ' . $source);
            $failures = $this->test([$entry], 2)['failures'];
            self::assertSame(['undecided'], array_column($failures, 'actual'), $source);
            self::assertStringContainsString($missing, $failures[0]['note']);
        }
        $entry['given']['App\Billing\Behind'] = [];
        $this->test([['expect' => 'billing'] + $entry], 0);
    }

    /**
     * What PHP implies about Stringable is settled before every ancestor is visited.
     *
     * @param array<string, string|list<string>> $facts
     */
    #[Test]
    #[TestWith([['extends' => 'RuntimeException', 'implements' => 'App\Contract\Failure']], 'Stringable parent')]
    #[TestWith([['implements' => ['Stringable', 'App\Contract\Failure']]], 'Stringable first')]
    #[TestWith([['implements' => ['App\Contract\Failure', 'Stringable']]], 'Stringable last')]
    public function itStaysOpenWhateverSettlesStringable(array $facts): void
    {
        $this->configureFacts();
        $entry = ['class' => 'App\Billing\Problem', 'given' => ['App\Billing\Problem' => $facts], 'expect' => 'billing'];

        $failures = $this->test([$entry], 2)['failures'];
        self::assertSame(['undecided'], array_column($failures, 'actual'));
        self::assertStringContainsString("{'App\\Contract\\Failure': {...}}", $failures[0]['note']);

        $entry['given']['App\Contract\Failure'] = [];
        $this->test([$entry], 0);
        $entry['given']['App\Contract\Failure'] = ['extends' => 'Acme\Log\Logger'];
        $this->test([['expect' => 'loggers'] + $entry], 0);
    }

    #[Test]
    public function itTreatsAPackageClassAsCheckDoes(): void
    {
        file_put_contents('qmx.yaml', Yaml::dump([
            'paths' => ['src'], 'fail_on' => 'warning',
            'architecture' => ['layers' => [
                ['name' => 'entities', 'attributes' => ['Orm\Entity']],
                ['name' => 'app', 'patterns' => ['App\**']],
                ['name' => '{package}-package', 'patterns' => ['Acme\{package}\**']],
            ], 'allow' => ['app' => []]],
        ], 8));
        $given = ['App\A' => []];

        $report = $this->test([
            // No declaration of a package is analysed, so it cannot call a template layer into being.
            ['edge' => 'App\A -> Acme\Log\FileLogger', 'kind' => 'new', 'given' => $given, 'expect' => 'unassigned'],
            ['edge' => 'App\A -> Acme\Log\FileLogger', 'kind' => 'new', 'given' => [...$given, 'Acme\Log\FileLogger' => []], 'expect' => self::VIOLATION],
        ], 0);

        self::assertContains('Attributes of Acme\Log\FileLogger are unknown here, as they are to "check".', $report['notices']);
        [$exit, , $error] = $this->invoke('architecture:test', $this->write([['edge' => 'Acme\Log\FileLogger -> App\A', 'expect' => 'allowed']]));
        self::assertSame(3, $exit);
        self::assertStringContainsString('"Acme\Log\FileLogger" belongs to a package', $error);
    }

    #[Test]
    public function itLetsAWitnessChangeTheOwner(): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'architecture' => ['layers' => [
            ['name' => '{bc}-role', 'patterns' => ['App\{bc}\*', 'App\*\{bc}']],
        ]]], 8));

        $this->test([
            ['class' => 'App\Z\A', 'expect' => 'Z-role'],
            ['class' => 'App\Z\A', 'given' => ['App\A\X' => []], 'expect' => 'A-role'],
        ], 0);
    }

    /**
     * @param array<string, list<array<string, string>>> $rule
     * @param list<string> $actual
     */
    #[Test]
    #[TestWith(['', [], []], 'nothing suppressed')]
    #[TestWith(["suppress_namespaces: [{subtree: App\\Billing}]\n", [], ['suppressed by "suppress_namespaces"']], 'root namespace')]
    #[TestWith(["suppress_paths: [{regex: '.*'}]\n", [], []], 'root path')]
    #[TestWith(['', ['suppress_namespaces' => [['subtree' => 'App\Billing']]], ['suppressed by the "suppress_namespaces" of the rule']], 'rule namespace')]
    #[TestWith(['', ['suppress_paths' => [['regex' => '.*']]], []], 'rule path')]
    #[TestWith(["suppress_paths: [{regex: '.*'}]\n", ['suppress_namespaces' => [['subtree' => 'App\Billing']], 'suppress_paths' => [['regex' => '.*']]], ['suppressed by the "suppress_namespaces" of the rule']], 'everything')]
    public function itAppliesNamespaceSuppressionsAndNoPathOnes(string $root, array $rule, array $actual): void
    {
        $this->configure($root, [self::VIOLATION => ['severity' => 'error', ...$rule]]);
        $report = $this->test([['edge' => 'App\Billing\Domain\A -> App\Billing\Api\B', 'kind' => 'new', 'expect' => ['roles' => self::VIOLATION]]], $actual === [] ? 0 : 2);

        self::assertSame(array_map(static fn(string $why): string => self::VIOLATION . ' ' . $why, $actual), array_column($report['failures'], 'actual'));
        self::assertCount(
            (int) str_contains($root, 'suppress_paths') + (int) isset($rule['suppress_paths']),
            array_filter($report['notices'], static fn(string $notice): bool => str_contains($notice, 'suppress_paths')),
        );
    }

    /** @param list<string> $arguments */
    #[Test]
    #[TestWith(['error', 'error', [], 0])]
    #[TestWith(['error', 'warning', [], 2])]
    #[TestWith(['warning', 'warning', [], 0])]
    #[TestWith(['none', 'error', [], 2])]
    #[TestWith(['{default: error, architecture.layer-violation: warning}', 'warning', [], 0])]
    #[TestWith(["{default: warning, 'architecture.*': none}", 'error', [], 2])]
    #[TestWith(['{default: error, architecture.layer-violation: warning}', 'warning', ['--fail-on=error'], 2])]
    public function itCountsOnlyARefusalThatFailsCheck(string $failOn, string $severity, array $arguments, int $exit): void
    {
        $this->configure('', [self::VIOLATION => ['severity' => $severity]], $failOn);
        $file = $this->write([['edge' => 'App\Billing\Domain\A -> App\Billing\Api\B', 'kind' => 'new', 'expect' => ['roles' => self::VIOLATION]]]);

        [$code, $output] = $this->invoke('architecture:test', $file, ...$arguments);

        self::assertSame($exit, $code, $output);
        self::assertSame($exit === 2, str_contains($output, \sprintf('as %s, which "fail_on" lets pass', $severity)));
    }

    #[Test]
    public function itSaysThatARuleIsOffEvenWhenEverythingHolds(): void
    {
        $this->configure('', [self::VIOLATION => ['enabled' => false]]);

        $report = $this->test([['edge' => 'App\Billing\Domain\A -> App\Billing\Api\B', 'kind' => 'new', 'expect' => 'allowed']], 0);

        self::assertContains('architecture.layer-violation is disabled or not selected, so it objects to nothing.', $report['notices']);
    }

    #[Test]
    #[TestWith(['error', 'architecture.unassigned-class', 0])]
    #[TestWith(['ignore', 'architecture.unassigned-class', 2])]
    #[TestWith(['ignore', 'unassigned', 0])]
    public function itTellsAMissingLayerFromARefusalOfIt(string $mode, string $expected, int $exit): void
    {
        $this->configure('', ['architecture.unassigned-class' => ['mode' => $mode]]);
        $entry = ['class' => 'App\Lost\Thing', 'expect' => ['roles' => $expected, 'subjects' => $expected]];

        self::assertCount($exit, $this->test([$entry], $exit)['failures'], 'One failure for each of the two views, or none.');
    }

    #[Test]
    public function itRefusesALayerNamedLikeAnAnswer(): void
    {
        file_put_contents('qmx.yaml', "paths: [src]\narchitecture: {layers: [{name: unassigned, patterns: ['App\\**']}]}\n");
        [$exit, , $error] = $this->invoke('architecture:test', $this->write([['class' => 'App\A', 'expect' => 'unassigned']]));

        self::assertSame(3, $exit);
        self::assertStringContainsString('a layer named "unassigned"', $error);
    }

    #[Test]
    public function itReportsEveryUnreadableEntryAtOnce(): void
    {
        [$exit, $output, $error] = $this->invoke('architecture:test', $this->write([
            ['edge' => 'App\A -> app\a', 'expect' => 'allowed'],
            ['edge' => 'App\A -> DateTime', 'expect' => 'allowed'],
            ['edge' => 'App\A -> App\0', 'expect' => 'allowed'],
        ]));

        self::assertSame([3, ''], [$exit, $output]);
        self::assertStringContainsString('[0].edge: "app\a" would depend on itself.', $error);
        self::assertStringContainsString('[1].edge: "DateTime" is declared by PHP itself', $error);
        self::assertStringContainsString('[2].edge: "App\0" is not a class name.', $error);
    }

    #[Test]
    #[TestWith(['max_reach_work'])]
    #[TestWith(['max_reach_output_bytes'])]
    public function itPutsAnExhaustedLimitAboveUnmetExpectations(string $limit): void
    {
        $this->configure('', [], 'warning', [$limit => 1]);
        $report = $this->test([
            ['class' => 'App\Billing\Domain\A', 'expect' => ['subjects' => 'orders']],
            ['edge' => 'App\Billing\Domain\A -> App\Glue\B -> App\Stock\Domain\C', 'kind' => 'new', 'expect' => ['subjects' => 'architecture.forbidden-reach']],
        ], 4);

        self::assertStringContainsString('architecture.' . $limit, $report['error']);
        self::assertArrayNotHasKey('failures', $report);
        $this->configure();
        $this->test([['edge' => 'App\Billing\Api\A -> App\Billing\Domain\B', 'expect' => 'allowed']], 0);
    }

    /** The limit is promised to one case, however many of them are judged together. */
    #[Test]
    public function itDoesNotChargeOneCaseForAnother(): void
    {
        $edge = 'App\Billing\Api\A -> App\Billing\Domain\B';
        $alone = array_map(static fn(DependencyType $kind): array => ['edge' => $edge, 'kind' => $kind->value, 'expect' => 'allowed'], DependencyType::cases());
        $enough = null;
        foreach (range(1, 60) as $limit) {
            $this->configure('', [], 'warning', ['max_reach_work' => $limit]);
            [$code] = $this->invoke('architecture:test', $this->write($alone));
            if ($code === 0) {
                $enough = $limit;
                break;
            }
            self::assertSame(4, $code);
        }
        self::assertNotNull($enough);

        $this->test([['edge' => $edge, 'expect' => 'allowed']], 0);
    }

    #[Test]
    public function itAcceptsAFileNamedByANumber(): void
    {
        rename($this->write([['class' => 'App\Billing\Domain\A', 'expect' => ['subjects' => 'orders']]]), '123');

        self::assertSame('123', $this->json(2, 'architecture:test', '123')['failures'][0]['file']);
    }

    #[Test]
    public function itSaysWhatItCouldNotKnow(): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'architecture' => ['views' => [
            'left' => ['layers' => [['name' => 'left', 'patterns' => ['App\Left\**']]]],
            'right' => ['layers' => [['name' => 'right', 'patterns' => ['App\Right\**', 'Nobody\**']]]],
        ]]], 8));

        $notices = $this->test([
            ['edge' => 'App\Left\A -> App\Right\B', 'kind' => 'new', 'expect' => 'allowed'],
            ['edge' => 'App\Right\A -> Nobody\Owns\B', 'kind' => 'new', 'expect' => 'allowed'],
        ], 0)['notices'];

        self::assertContains('No single view has a layer for both App\Left\A and App\Right\B, so no view judged the two together.', $notices);
        self::assertNotContains('No single view has a layer for both App\Right\A and Nobody\Owns\B, so no view judged the two together.', $notices);
        self::assertContains('Neither the project nor an installed package claims Nobody\Owns\B; it was judged as a class nobody analyses. If it is yours, name it in "given".', $notices);
    }

    #[Test]
    public function itRepeatsWhatTheRuleSaid(): void
    {
        $entry = ['edge' => 'App\Billing\Domain\A -> App\Glue\B -> App\Stock\Domain\C', 'kind' => 'new', 'expect' => 'allowed'];
        $failure = $this->test([$entry], 2)['failures'][0];

        self::assertStringContainsString('forbidden route "around"', $failure['objections'][0]);
        self::assertStringContainsString($failure['objections'][0], $this->invoke('architecture:test', $this->write([$entry]))[1]);
    }

    #[Test]
    public function itPrintsKindsWithOneAnswerTogether(): void
    {
        [$exit, $output] = $this->invoke('architecture:test', $this->write([
            ['edge' => 'App\{bc}\Domain\A -> App\{bc}\Api\B', 'with' => ['bc' => 'Billing'], 'expect' => 'allowed'],
        ]));

        self::assertSame(2, $exit);
        self::assertStringContainsString("policy-tests.yaml [0] with bc=Billing\n  App\\Billing\\Domain\\A -> App\\Billing\\Api\\B\n  view roles, every kind: expected no objection, got architecture.layer-violation\n", $output);
        self::assertStringContainsString('15 case(s) of 1 expectation(s) judged: 1 expectation(s) not met.', $output);
    }

    /**
     * @param array<string, array<string, mixed>> $rules
     * @param array<string, int> $architecture
     */
    private function configure(string $root = '', array $rules = [], string $failOn = 'warning', array $architecture = []): void
    {
        file_put_contents('qmx.yaml', $root . "fail_on: {$failOn}\n" . Yaml::dump([
            'paths' => ['src'],
            'rules' => $rules + ['architecture.unassigned-class' => ['mode' => 'error']],
            'architecture' => $architecture + ['views' => [
                'roles' => [
                    'layers' => [
                        ['name' => '{bc}-domain', 'patterns' => ['App\{bc}\Domain\**']],
                        ['name' => '{bc}-api', 'patterns' => ['App\{bc}\Api\**']],
                        ['name' => '{bc}-port', 'patterns' => ['App\{bc}\Port\**']],
                    ],
                    'allow' => [
                        '{bc}-api' => ['{bc}-domain', ['target' => '*-domain', 'relations' => ['type_reference']]],
                        '{bc}-domain' => ['*-domain', '*-port'],
                    ],
                ],
                'subjects' => [
                    'layers' => [
                        ['name' => 'billing', 'patterns' => ['App\Billing\**']],
                        ['name' => 'orders', 'patterns' => ['App\Orders\**'], 'exposes' => ['App\Orders\Port\**']],
                        ['name' => 'stock', 'patterns' => ['App\Stock\**']],
                        ['name' => 'left', 'patterns' => ['App\Left\**']],
                        ['name' => 'right', 'patterns' => ['App\Right\**']],
                    ],
                    'allow' => ['billing' => ['orders', 'stock'], 'left' => ['righ*'], 'right' => ['lef*']],
                    'forbid_reach' => [['name' => 'around', 'from' => 'billing', 'to' => 'stock', 'via' => 'unassigned']],
                ],
            ]],
        ], 10));
    }

    private function configureFacts(string $contract = 'Acme\Log\Logger'): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'architecture' => ['views' => ['roles' => ['acyclic' => false, 'allow' => ['named' => ['billing'], 'billing' => ['named']], 'layers' => [
            ['name' => 'named', 'patterns' => ['App\Named\**']],
            ['name' => 'entities', 'attributes' => ['Orm\Entity']],
            ['name' => 'mapped', 'member_attributes' => ['Orm\Column']],
            ['name' => 'loggers', 'implements' => [$contract]],
            ['name' => 'billing', 'patterns' => ['App\Billing\**']],
        ]]]]], 10));
    }

    /**
     * Writes the classes of a route and returns the entry that asks about it.
     *
     * @param non-empty-list<string> $classes
     *
     * @return array{edge: string, kind: string}
     */
    private function plant(array $classes, DependencyType $kind): array
    {
        foreach ($classes as $index => $class) {
            $this->declare($class, isset($classes[$index + 1]) ? self::link('\App\\' . $classes[$index + 1], $kind) : '');
        }

        return ['edge' => implode(' -> ', array_map(static fn(string $class): string => 'App\\' . $class, $classes)), 'kind' => $kind->value];
    }

    private function declare(string $class, string $code): void
    {
        $file = 'src/' . str_replace('\\', '/', $class) . '.php';
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o700, true);
        }
        $at = (int) strrpos($class, '\\');
        [$before, $header, $body] = explode('|', $code . '||');
        file_put_contents($file, \sprintf("<?php\nnamespace App\\%s;\n%s\nclass %s %s { %s }\n", substr($class, 0, $at), $before, substr($class, $at + 1), $header, $body));
    }

    /** The smallest source of one dependency kind: attributes, header and body of the class. */
    private static function link(string $target, DependencyType $kind): string
    {
        $inBody = static fn(string $code): string => '||public function f() { ' . $code . ' }';

        return match ($kind) {
            DependencyType::Extends => "|extends {$target}|",
            DependencyType::Implements => "|implements {$target}|",
            DependencyType::TraitUse => "||use {$target};",
            DependencyType::New_ => $inBody("new {$target}();"),
            DependencyType::StaticCall => $inBody("{$target}::m();"),
            DependencyType::StaticPropertyFetch => $inBody("return {$target}::\$p;"),
            DependencyType::ClassConstFetch => $inBody("return {$target}::X;"),
            DependencyType::TypeHint => "||public function f({$target} \$v) {}",
            DependencyType::Catch_ => $inBody("try { g(); } catch ({$target} \$e) {}"),
            DependencyType::Instanceof_ => $inBody("return \$this->v instanceof {$target};"),
            DependencyType::Attribute => "#[{$target}]||",
            DependencyType::AttributeArgument => "#[\\Acme\\Log\\Logger({$target}::class)]||",
            DependencyType::PropertyType => "||private {$target} \$v;",
            DependencyType::ConstantType => "||const {$target} V = null;",
            DependencyType::Docblock => "||/** @param list<{$target}> \$v */ public function f(array \$v) {}",
        };
    }

    /** @param list<array<string, mixed>> $entries */
    private function write(array $entries): string
    {
        // An empty map and an empty list are one array in PHP; `{}` is what an author writes.
        file_put_contents('policy-tests.yaml', Yaml::dump($entries, 1, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));

        return 'policy-tests.yaml';
    }

    /**
     * @param list<array<string, mixed>> $entries
     *
     * @return array<string, mixed>
     */
    private function test(array $entries, int $exit): array
    {
        return $this->json($exit, 'architecture:test', $this->write($entries));
    }

    /** @return array<string, mixed> */
    private function json(int $exit, string ...$arguments): array
    {
        [$code, $output, $error] = $this->invoke(...[...array_values($arguments), '--format=json']);
        self::assertSame($exit, $code, $output . $error);

        return (array) json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{int, string, string} */
    private function invoke(string ...$arguments): array
    {
        $arguments = array_values($arguments);
        if ($arguments[0] === 'check') {
            $arguments[] = '--no-cache';
        }
        $output = new SplitStreamConsoleOutput(stderrDecorated: false);
        $code = $this->app->doRun(new ArgvInput(['qmx', ...$arguments]), $output);

        return [$code, $output->standardOutputContent(), $output->errorOutputContent()];
    }
}
