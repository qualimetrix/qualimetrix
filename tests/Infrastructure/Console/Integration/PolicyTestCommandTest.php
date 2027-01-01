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
use Qualimetrix\Analysis\Policy\Architecture\Expectation\PackageTypes;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\PolicyExpectations;
use Qualimetrix\Analysis\Run\ArchitectureJudgement\ArchitectureJudgement;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\PolicyTest\ObjectionWeight;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyNotices;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestCommand;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestPresenter;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestReport;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Infrastructure\Console\Support\OpenedFiles;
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
#[CoversClass(PackageTypes::class)]
#[CoversClass(DeclaredSupertypeReader::class)]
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
        $this->configure(ordersMode: 'signature');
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
        $entries[] = $this->plant(['Orders\Port\Visible', 'Orders\Domain\First'], DependencyType::TypeHint) + ['signature' => true];
        $entries[] = $this->plant(['Orders\Port\Hidden', 'Orders\Domain\Second'], DependencyType::PropertyType) + ['signature' => false];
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
            'architecture.contract-leak', 'architecture.forbidden-reach', 'architecture.group-cycle', 'architecture.internal-access',
            'architecture.layer-violation', 'architecture.unassigned-class',
        ], array_keys($rules), 'The tree has to provoke every rule the command can name.');

        self::assertSame(['architecture.contract-leak'], $answers['App\Orders\Port\Visible type_hint']['subjects']);
        self::assertArrayNotHasKey('subjects', $answers['App\Orders\Port\Hidden property_type'] ?? []);
        $report = $this->test($entries, 0);
        self::assertSame([], $report['failures']);
        self::assertSame(\count($entries), $report['judged']['cases']);
    }

    #[Test]
    public function itLeavesOnlySignatureDependentAnswersOpen(): void
    {
        $layer = ['name' => '{bc}', 'patterns' => ['App\{bc}\**'], 'exposes' => ['App\{bc}\Port\**']];
        $this->configure(architecture: ['views' => [
            'surface' => ['layers' => [$layer + ['encapsulation' => 'signature']]],
            'strict' => ['layers' => [$layer + ['encapsulation' => 'strict']]],
            'ordinary' => ['layers' => [$layer]],
        ]]);
        $edge = 'App\Orders\Port\Api -> App\Orders\Domain\Detail';
        $leak = 'architecture.contract-leak';
        $both = ['surface' => $leak, 'strict' => $leak];
        $strict = ['strict' => $leak];
        $types = ['type_hint', 'property_type', 'constant_type'];
        $this->test([
            ['edge' => $edge, 'kind' => $types, 'signature' => true, 'expect' => $both],
            ['edge' => $edge, 'kind' => $types, 'signature' => false, 'expect' => $strict],
            ['edge' => $edge, 'kind' => ['extends', 'implements'], 'expect' => $both],
            ['edge' => $edge, 'kind' => ['new', 'trait_use', 'docblock'], 'expect' => $strict],
            ['edge' => 'App\Orders\Port\Api -> App\Orders\Port\Model', 'kind' => 'type_hint', 'expect' => 'allowed'],
        ], 0);

        foreach ([$both, $strict] as $expected) {
            $failures = $this->test([['edge' => $edge, 'kind' => $types, 'expect' => $expected]], 2)['failures'];
            self::assertSame(['surface'], array_column($failures, 'view'));
            self::assertSame(['undecided'], array_column($failures, 'actual'));
            self::assertEqualsCanonicalizing($types, $failures[0]['kinds']);
            self::assertStringContainsString('signature', $failures[0]['note']);
        }
        $route = 'App\Orders\Port\Start -> ' . $edge;
        $failures = $this->test([['edge' => $route, 'kind' => 'type_hint', 'expect' => 'allowed']], 2)['failures'];
        self::assertSame(['surface' => 'undecided', 'strict' => $leak], array_column($failures, 'actual', 'view'));

        $failures = $this->test([['edge' => $edge, 'expect' => $strict]], 2)['failures'];
        $byAnswer = array_column($failures, 'kinds', 'actual');
        self::assertEqualsCanonicalizing($types, $byAnswer['undecided']);
        self::assertEqualsCanonicalizing(['extends', 'implements'], $byAnswer[$leak]);

        $this->configure(rules: [$leak => ['enabled' => false]], ordersMode: 'signature');
        $this->test([['edge' => $edge, 'kind' => $types, 'expect' => ['roles' => self::VIOLATION, 'subjects' => 'allowed']]], 0);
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
    #[TestWith([['App\Billing\Thing' => ['attributes' => 'Orm\Entity'], 'Orm\Entity' => []], 'entities', []], 'attribute')]
    #[TestWith([['App\Billing\Thing' => ['member_attributes' => 'Orm\Column'], 'Orm\Column' => []], 'mapped', []], 'member attribute')]
    #[TestWith([['App\Billing\Thing' => ['implements' => 'Acme\Log\Logger']], 'loggers', []], 'interface of a package')]
    #[TestWith([['App\Billing\Thing' => ['extends' => 'Acme\Log\FileLogger']], 'loggers', []], 'ancestor two links away')]
    #[TestWith([['App\Billing\Thing' => ['extends' => 'Acme\Log\Missing']], 'billing', ['undecided']], 'missing ancestor')]
    #[TestWith([['App\Billing\Thing' => ['implements' => 'Acme\Log\Missing']], 'billing', ['undecided']], 'missing interface')]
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
    #[TestWith(['class Back extends \App\Billing\Behind {}', 'Acme\Log\Logger', "'App\\Billing\\Behind': {...}"], 'parent')]
    #[TestWith(['class Back implements \App\Billing\Behind {}', 'Acme\Log\Logger', "'App\\Billing\\Behind': {...}"], 'interface')]
    #[TestWith(['class Back { use \App\Billing\Behind; }', '\Stringable', "'App\\Billing\\Behind': {...}"], 'trait')]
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
        $entry['given'] += ['App\Billing\Behind' => []];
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

        $entry['given']['App\Contract\Failure'] = ['interface' => true];
        $this->test([$entry], 0);
        $entry['given'] = ['App\Contract\Failure' => ['interface' => true, 'extends' => 'Acme\Log\Logger']] + $entry['given'];
        $this->test([['expect' => 'loggers'] + $entry], 0);
    }

    /**
     * Every declaration on disk carries the fact, so that whoever reads one can be told by the answer.
     *
     * @param 'facts'|'plain'|'undecided' $unstated what the policy answers without `given`
     */
    #[Test]
    #[DataProvider('sourcesOfClasses')]
    public function itKnowsOnlyWhatPackagesDeclareAndTheFileStates(string $class, string $fact, string $unstated): void
    {
        $stated = $this->declareEverywhere($fact);

        self::assertSame(
            $class === 'Acme\Log\Subject' ? [$unstated, 'refused', 'refused'] : [$unstated, 'plain', 'facts'],
            array_map(fn(?array $facts): string => $this->layerOf($class, $facts), [null, [], $stated]),
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function sourcesOfClasses(): iterable
    {
        foreach (['implements', 'extends', 'attribute', 'trait'] as $fact) {
            yield "project, {$fact}" => ['App\Subject', $fact, 'undecided'];
            yield "package, {$fact}" => ['Acme\Log\Subject', $fact, $fact === 'attribute' ? 'plain' : 'facts'];
            yield "package prefix falling back into the project, {$fact}" => ['Acme\Log\Fallback', $fact, 'undecided'];
            yield "nobody, {$fact}" => ['Nobody\Subject', $fact, 'undecided'];
        }
    }

    /** PHP's own classes end no edge, and as ancestors they are known on every machine. */
    #[Test]
    #[TestWith(['\Countable', 'implements', 'ArrayObject', 'facts'])]
    #[TestWith(['\ArrayObject', 'extends', 'RecursiveArrayIterator', 'plain'])]
    #[TestWith(['\ArrayIterator', 'extends', 'RecursiveArrayIterator', 'facts'])]
    #[TestWith(['\Attribute', 'attributes', 'Attribute', 'plain'])]
    #[TestWith(['\Stringable', 'implements', 'RuntimeException', 'facts'])]
    public function itKnowsTheClassesOfPhp(string $type, string $criterion, string $parent, string $layer): void
    {
        $this->configureFact($criterion, $type);

        self::assertSame($layer, $this->layerOf('App\Subject', ['extends' => $parent]));
    }

    #[Test]
    public function itOpensNoFileOutsidePackages(): void
    {
        $root = realpath('.') . '/';
        $answers = [];
        $opened = [];
        foreach (['implements', 'extends', 'attribute', 'trait'] as $fact) {
            $this->declareEverywhere($fact);
            array_push($opened, ...OpenedFiles::during(function () use (&$answers): void {
                foreach (['App\Subject', 'Acme\Log\Subject', 'Acme\Log\Fallback', 'Nobody\Subject'] as $class) {
                    $answers[] = $this->layerOf($class, null);
                }
                $answers[] = $this->layerOf('App\Subject', ['extends' => ['App\Contract']]);
            }));
        }

        $declarations = array_values(array_unique(array_filter(
            array_map(realpath(...), $opened),
            static fn(string|false $file): bool => $file !== false && str_starts_with($file, $root) && str_ends_with($file, '.php'),
        )));
        self::assertContains($root . 'vendor/acme/log/Subject.php', $declarations, 'The recorder has to see what is read.');
        self::assertSame([], array_values(array_filter($declarations, static fn(string $file): bool => !str_starts_with($file, $root . 'vendor/'))));
        self::assertCount(20, $answers);
    }

    /** Thousands of cases ask about the same few package classes. */
    #[Test]
    public function itReadsAPackageClassOnce(): void
    {
        $this->configureFacts();
        $file = $this->write([[
            'class' => 'App\Billing\{name}', 'with' => ['name' => ['A', 'B', 'C']], 'expect' => 'loggers',
            'given' => ['App\Billing\{name}' => ['extends' => 'Acme\Log\BaseLogger']],
        ]]);
        $code = null;
        $opened = OpenedFiles::during(function () use ($file, &$code): void {
            [$code] = $this->invoke('architecture:test-policy', $file);
        });

        self::assertSame(0, $code);
        self::assertCount(1, array_filter($opened, static fn(string $path): bool => str_ends_with($path, '/BaseLogger.php')));
    }

    /** A package linked from elsewhere is edited together with the project. */
    #[Test]
    public function itReadsNoPackageLinkedFromTheProject(): void
    {
        $this->declareEverywhere('implements');
        rename('vendor/acme/log', 'log');
        self::assertTrue(symlink(getcwd() . '/log', 'vendor/acme/log'));

        self::assertSame(['undecided', 'refused'], [$this->layerOf('Acme\Log\Subject', null), $this->layerOf('Acme\Log\Subject', [])]);

        // An analysed copy of a package is code of the project.
        file_put_contents('qmx.yaml', str_replace('- src', "- src\n    - log", (string) file_get_contents('qmx.yaml')));
        self::assertSame(['undecided', 'plain'], [$this->layerOf('Acme\Log\Subject', null), $this->layerOf('Acme\Log\Subject', [])]);
    }

    /** A package nobody could read calls no layer into being, exactly as in `check`. */
    #[Test]
    public function itCreatesNoTemplateInstanceForALinkedPackage(): void
    {
        rename('vendor/acme/log', 'log');
        self::assertTrue(symlink(getcwd() . '/log', 'vendor/acme/log'));
        file_put_contents('src/Asker.php', '<?php namespace App; class Asker { public function f(\Acme\Log\Logger $logger) {} }');
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'fail_on' => 'warning', 'architecture' => ['layers' => [
            ['name' => 'app', 'patterns' => ['App\**']],
            ['name' => '{package}-package', 'patterns' => ['Acme\{package}\**']],
        ], 'allow' => ['app' => []]]], 8));

        self::assertSame(['architecture.empty-template'], array_column($this->json(2, 'check', '--no-snapshot', '--all', '--only-rule=' . self::VIOLATION)['violations'], 'channel'));
        $this->test([['edge' => 'App\Asker -> Acme\Log\Logger', 'kind' => 'type_hint', 'expect' => 'unassigned']], 0);
    }

    /** `check` reads no attribute of a package, true or not, and gives the class to the next layer. */
    #[Test]
    #[TestWith(['attributes', 'facts', 'architecture.layer-violation'])]
    #[TestWith(['attributes', 'plain', 'allowed'])]
    #[TestWith(['member_attributes', 'facts', 'architecture.layer-violation'])]
    #[TestWith(['member_attributes', 'plain', 'allowed'])]
    public function itIgnoresAttributesOfAPackageAsCheckDoes(string $criterion, string $permitted, string $answer): void
    {
        $mark = '#[\Acme\Log\Mark]';
        $body = static fn(string $name): string => $criterion === 'attributes' ? "{$mark} interface {$name} {}" : "interface {$name} { {$mark} public function f(): void; }";
        file_put_contents('vendor/acme/log/Mark.php', '<?php namespace Acme\Log; #[\Attribute] class Mark {}');
        file_put_contents('vendor/acme/log/Port.php', '<?php namespace Acme\Log; ' . $body('Port'));
        file_put_contents('src/Marked.php', '<?php namespace App; ' . $body('Marked'));
        file_put_contents('src/Asker.php', '<?php namespace App; class Asker { public function f(\Acme\Log\Port $port) {} }');
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'fail_on' => 'warning', 'architecture' => ['layers' => [
            ['name' => 'asker', 'patterns' => ['App\Asker']],
            ['name' => 'facts', $criterion => ['Acme\Log\Mark']],
            ['name' => 'plain', 'patterns' => ['**']],
        ], 'allow' => ['asker' => [$permitted], 'facts' => ['plain']]]], 8));

        $violations = $this->json($answer === 'allowed' ? 0 : 1, 'check', '--no-snapshot', '--all', '--only-rule=' . self::VIOLATION)['violations'];
        self::assertCount($answer === 'allowed' ? 0 : 1, $violations);
        $this->test([['edge' => 'App\Asker -> Acme\Log\Port', 'kind' => 'type_hint', 'expect' => $answer]], 0);
    }

    /** A class of a package uses a trait of the project, and the trait alone can make it Stringable. */
    #[Test]
    public function itDoubtsAPackageClassBuiltOnAProjectTrait(): void
    {
        $this->configureFact('implements', '\Stringable');
        file_put_contents('vendor/acme/log/Back.php', '<?php namespace Acme\Log; class Back { use \App\Text; }');
        $answer = fn(array $given): string => $this->answerFor('Acme\Log\Back', $given);

        self::assertSame(['undecided', 'plain', 'facts'], [
            $answer([]),
            $answer(['App\Text' => []]),
            $answer(['App\Text' => ['implements' => 'Stringable']]),
        ]);
    }

    /** The clause removes the class whatever the criterion answers, and the rules about routes still hold their peace. */
    #[Test]
    public function itDoubtsEveryClassALayerCannotAnswerFor(): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'fail_on' => 'warning', 'architecture' => ['layers' => [
            ['name' => 'odd', 'implements' => ['Acme\Log\Logger'], 'exclude' => ['patterns' => ['App\Left\**', 'App\Right\**']]],
            ['name' => 'left', 'patterns' => ['App\Left\**']],
            ['name' => 'right', 'patterns' => ['App\Right\**']],
        ], 'allow' => ['left' => ['righ*'], 'right' => ['lef*']]]], 8));
        $route = ['edge' => 'App\Left\A -> App\Right\B -> App\Left\C', 'kind' => 'new'];

        self::assertSame(['undecided'], array_column($this->test([$route + ['expect' => 'allowed']], 2)['failures'], 'actual'));
        $this->test([$route + ['given' => ['App\Left\A' => [], 'App\Right\B' => [], 'App\Left\C' => []], 'expect' => 'architecture.group-cycle']], 0);
    }

    /** Stated links are judged too, and a doubt about their ends would hide an objection. */
    #[Test]
    public function itDoubtsTheEndsOfStatedLinks(): void
    {
        $this->configureFacts();
        $entry = static fn(array $given): array => ['class' => 'App\Named\X', 'given' => ['App\Named\X' => ['extends' => 'App\Billing\Base'], ...$given], 'expect' => 'named'];

        $open = $this->test([$entry([])], 2)['failures'];
        self::assertSame(['undecided'], array_column($open, 'actual'));
        self::assertStringContainsString("{'App\Billing\Base': {...}}", $open[0]['note']);
        $this->test([$entry(['App\Billing\Base' => []]), $entry(['App\Billing\Base' => [], 'App\Lost\Witness' => []])], 0);
        self::assertSame([self::VIOLATION . ' as warning, which "fail_on" lets pass'], array_column($this->test([$entry(['App\Billing\Base' => ['implements' => 'Acme\Log\Logger']])], 2)['failures'], 'actual'));
    }

    /**
     * What an interface extends counts as its interface too, and `check` over the same declarations agrees.
     *
     * @param array<string, array<string, bool|string>> $given
     */
    #[Test]
    #[TestWith([[], 'Acme\Log\Logger'], 'interface of a package')]
    #[TestWith([[], '\Countable'], 'interface of PHP')]
    #[TestWith([['App\Contract' => ['interface' => true]], 'App\Contract'], 'interface of the project')]
    #[TestWith([['App\Contract' => ['interface' => true, 'extends' => 'Countable']], 'App\Contract'], 'interface with a parent')]
    public function itTakesAnInterfaceAtItsWord(array $given, string $contract): void
    {
        file_put_contents('src/Port.php', '<?php namespace App; interface Port extends \\' . ltrim($contract, '\\') . ' {}');
        file_put_contents('src/Contract.php', '<?php namespace App; interface Contract {}');
        file_put_contents('src/Asker.php', '<?php namespace App; class Asker { public function f(Port $port) {} }');
        $given['App\Port'] = ['interface' => true, 'extends' => $contract];
        foreach (['implements', 'extends'] as $criterion) {
            $this->configureFact($criterion, $contract);
            $this->test([['class' => 'App\Port', 'given' => $given, 'expect' => 'facts']], 0);
            $this->assertCheckRefuses('App\Asker');
        }
    }

    /** The kind and the ancestry of a package interface come from the package, whatever else is stated. */
    #[Test]
    public function itKeepsThePackageInterfaceThatExtendsOneOfTheProject(): void
    {
        $this->configureFact('implements', 'App\Contract');
        file_put_contents('vendor/acme/log/Port.php', '<?php namespace Acme\Log; interface Port extends \App\Contract {}');
        file_put_contents('src/Contract.php', '<?php namespace App; interface Contract {}');
        file_put_contents('src/Asker.php', '<?php namespace App; class Asker { public function f(\Acme\Log\Port $port) {} }');
        $this->assertCheckRefuses('App\Asker');

        self::assertSame(['facts', 'facts', 'refused'], [
            $this->answerFor('Acme\Log\Port', []),
            $this->answerFor('Acme\Log\Port', ['App\Contract' => ['interface' => true]]),
            $this->answerFor('Acme\Log\Port', ['Acme\Log\Port' => ['interface' => true]]),
        ]);
    }

    private function assertCheckRefuses(string $source): void
    {
        $violations = $this->json(1, 'check', '--no-snapshot', '--all', '--only-rule=' . self::VIOLATION)['violations'];
        self::assertCount(1, array_filter($violations, static fn(array $violation): bool => str_contains($violation['subject'], $source)));
    }

    /** @param array<string|int, array<string, mixed>> $given */
    #[Test]
    #[TestWith([['App\A' => ['extends' => 'Acme\Log\Logger']], 'App\A: Acme\Log\Logger is an interface: add interface: true'])]
    #[TestWith([['App\A' => ['extends' => 'App\B'], 'App\B' => ['interface' => true]], 'App\A: App\B is an interface: add interface: true'])]
    #[TestWith([['App\A' => ['interface' => true, 'extends' => 'ArrayObject']], 'App\A: ArrayObject is a class.'])]
    #[TestWith([['App\A' => ['implements' => 'ArrayObject']], 'App\A: ArrayObject is a class.'])]
    #[TestWith([['App\A' => ['implements' => 'Acme\Log\FileLogger']], 'App\A: Acme\Log\FileLogger is a class.'])]
    #[TestWith([['App\A' => ['implements' => 'App\B'], 'App\B' => []], 'App\A: App\B is a class. If it is an interface of this project, add interface: true to it'])]
    #[TestWith([['App\A' => ['interface' => true, 'implements' => 'Countable']], 'App\A: an interface implements nothing'])]
    #[TestWith([['App\A' => ['extends' => ['App\B', 'App\C']]], 'App\A: a class has one parent'])]
    #[TestWith([['App\A' => ['interface' => false]], 'App\A.interface: write true'])]
    #[TestWith([['App\A' => ['interface' => null]], 'App\A.interface: write true'])]
    #[TestWith([['Acme\Log\BaseLogger' => []], 'Acme\Log\BaseLogger: the facts of this class come from its package'])]
    #[TestWith([['Acme\Log\Missing' => []], 'Acme\Log\Missing: the facts of this class come from its package'])]
    #[TestWith([['App\a' => []], '"App\A" and "App\a" are one class'])]
    #[TestWith([['123' => [], 'App\A' => []], '"123" is not a class name'])]
    public function itRefusesFactsThatFitNoDeclaration(array $given, string $problem): void
    {
        [$exit, , $error] = $this->invoke('architecture:test-policy', $this->write([['class' => 'App\A', 'given' => $given, 'expect' => 'billing']]));

        self::assertSame(3, $exit);
        self::assertStringContainsString('policy-tests.yaml [0]', $error);
        self::assertStringContainsString($problem, $error);
    }

    /** A question may be about a link PHP itself would refuse; only stated facts have to be possible. */
    #[Test]
    public function itAsksAboutAnyLink(): void
    {
        $this->configureFacts();
        $given = ['App\Named\A' => ['implements' => 'Countable'], 'App\Named\Port' => ['interface' => true, 'extends' => ['Countable', 'Stringable']]];
        foreach (['App\Named\A -> Acme\Log\Missing', 'App\Named\A -> Acme\Log\Logger', 'App\Named\A -> App\Named\Port', 'App\Named\Port -> Acme\Log\FileLogger'] as $edge) {
            $answer = $this->invoke('architecture:test-policy', $this->write([['edge' => $edge, 'kind' => ['extends', 'implements'], 'given' => $given, 'expect' => 'allowed']]));
            self::assertContains($answer[0], [0, 2], $answer[2]);
        }
    }

    /** What counts is what the author wrote, in every position alike. */
    #[Test]
    #[TestWith(['Acme\Log\Logger', 'Acme\Log\logger', 3])]
    #[TestWith(['Acme\Log\logger', 'Acme\Log\Logger', 3])]
    #[TestWith(['Acme\Log\logger', 'Acme\Log\logger', 0])]
    #[TestWith(['Acme\Log\Logger', 'Acme\Log\Logger', 0])]
    public function itAcceptsOneSpellingOfAClass(string $target, string $interface, int $exit): void
    {
        file_put_contents('vendor/composer/autoload_classmap.php', "<?php\n\$vendorDir = dirname(__DIR__);\nreturn array(\n    'Acme\\\\Log\\\\Logger' => \$vendorDir . '/acme/log/Logger.php',\n    'Acme\\\\Log\\\\logger' => \$vendorDir . '/acme/log/Logger.php',\n);\n");
        $this->configureFact('implements', 'Acme\Log\Logger');

        [$code, , $error] = $this->invoke('architecture:test-policy', $this->write([[
            'edge' => 'Asker -> Acme\Log\{name}', 'kind' => 'new', 'with' => ['name' => basename(str_replace('\\', '/', $target))],
            'given' => ['Asker' => ['implements' => $interface]], 'expect' => 'allowed',
        ]]));

        self::assertSame($exit, $code, $error);
        self::assertSame($exit === 3, str_contains($error, 'are one class. Write it one way.'));
    }

    #[Test]
    public function itDoesNotCertifyLiveDirectoriesFromHypotheticalClasses(): void
    {
        $this->configure(architecture: ['views' => ['subjects' => [
            'layers' => [['name' => 'billing', 'patterns' => ['App\Billing\**']]],
            'required_roots' => ['missing/Billing' => ['billing']],
        ]]]);
        $report = $this->test([['class' => 'App\Billing\Invoice', 'expect' => ['subjects' => 'billing']]], 0);
        self::assertStringContainsString('required_roots', implode(' ', $report['notices']));
        self::assertStringContainsString('check --strict-policy', implode(' ', $report['notices']));
    }

    #[Test]
    public function itFindsPackagesWithoutPrefixes(): void
    {
        file_put_contents('vendor/composer/installed.json', '{"packages":[{"install-path":"../acme/log","autoload":{"classmap":["."]}}]}');
        file_put_contents('vendor/composer/autoload_classmap.php', "<?php\n\$vendorDir = dirname(__DIR__);\nreturn array(\n    'Acme\\\\Log\\\\Logger' => \$vendorDir . '/acme/log/Logger.php',\n);\n");

        $report = $this->test([['class' => 'App\Billing\Domain\A', 'given' => ['App\Billing\Domain\A' => ['implements' => 'Acme\Log\Logger']], 'expect' => ['subjects' => 'billing', 'roles' => 'Billing-domain']]], 0);

        self::assertSame([], $report['notices']);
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
        ], 0);

        self::assertStringNotContainsString('unknown here', implode($report['notices']));
        [$exit, , $error] = $this->invoke('architecture:test-policy', $this->write([['edge' => 'Acme\Log\FileLogger -> App\A', 'expect' => 'allowed']]));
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

        [$code, $output] = $this->invoke('architecture:test-policy', $file, ...$arguments);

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
        [$exit, , $error] = $this->invoke('architecture:test-policy', $this->write([['class' => 'App\A', 'expect' => 'unassigned']]));

        self::assertSame(3, $exit);
        self::assertStringContainsString('a layer named "unassigned"', $error);
    }

    /** The witness calls the layer into being, though nobody asks about the witness. */
    #[Test]
    public function itRefusesATemplateThatNamesALayerLikeAnAnswer(): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'architecture' => ['layers' => [
            ['name' => '{ctx}', 'patterns' => ['App\{ctx}\**']], ['name' => 'fallback', 'patterns' => ['App\*']],
        ]]], 8));
        $entry = ['class' => 'App\X', 'expect' => 'fallback'];

        $this->test([$entry], 0);
        self::assertStringContainsString('a layer named "unassigned"', $this->test([['given' => ['App\unassigned\W' => []]] + $entry], 3)['error']);
    }

    #[Test]
    public function itReportsEveryUnreadableEntryAtOnce(): void
    {
        [$exit, $output, $error] = $this->invoke('architecture:test-policy', $this->write([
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
            [$code] = $this->invoke('architecture:test-policy', $this->write($alone));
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

        self::assertSame('123', $this->json(2, 'architecture:test-policy', '123')['failures'][0]['file']);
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
            ['edge' => 'Nobody\Starts\A -> Nobody\Passes\B -> App\Right\C', 'kind' => 'new', 'expect' => 'allowed'],
        ], 0)['notices'];

        self::assertContains('No single view has a layer for both App\Left\A and App\Right\B, so no view judged the two together.', $notices);
        self::assertNotContains('No single view has a layer for both App\Right\A and Nobody\Owns\B, so no view judged the two together.', $notices);
        foreach (['Nobody\Owns\B', 'Nobody\Starts\A', 'Nobody\Passes\B'] as $class) {
            self::assertContains("Neither the project nor an installed package claims {$class}; it was judged as a class of the project. Check the spelling, or install its package.", $notices);
        }
    }

    #[Test]
    public function itRepeatsWhatTheRuleSaid(): void
    {
        $entry = ['edge' => 'App\Billing\Domain\A -> App\Glue\B -> App\Stock\Domain\C', 'kind' => 'new', 'expect' => 'allowed'];
        $failure = $this->test([$entry], 2)['failures'][0];

        self::assertStringContainsString('forbidden route "around"', $failure['objections'][0]['message']);
        self::assertStringContainsString($failure['objections'][0]['message'], $this->invoke('architecture:test-policy', $this->write([$entry]))[1]);
    }

    #[Test]
    public function itKeepsWhatTheRuleSaidAboutEachKind(): void
    {
        $edge = 'App\Billing\Domain\A -> App\Billing\Api\B';
        $failure = $this->test([['edge' => $edge, 'expect' => 'allowed']], 2)['failures'][0];
        $alone = [];
        foreach (DependencyType::cases() as $kind) {
            foreach ($this->test([['edge' => $edge, 'kind' => $kind->value, 'expect' => 'allowed']], 2)['failures'][0]['objections'] as $objection) {
                $alone[$kind->value][] = $objection['message'];
            }
        }
        $together = [];
        foreach ($failure['objections'] as $objection) {
            foreach ($objection['kinds'] as $kind) {
                $together[$kind][] = $objection['message'];
            }
        }
        ksort($alone);
        ksort($together);

        self::assertSame($alone, $together);
        self::assertGreaterThan(1, \count($failure['objections']));
    }

    #[Test]
    public function itPrintsKindsWithOneAnswerTogether(): void
    {
        [$exit, $output] = $this->invoke('architecture:test-policy', $this->write([
            ['edge' => 'App\{bc}\Domain\A -> App\{bc}\Api\B', 'with' => ['bc' => 'Billing'], 'expect' => 'allowed'],
        ]));

        self::assertSame(2, $exit);
        self::assertStringContainsString("policy-tests.yaml [0] with bc=Billing\n  App\\Billing\\Domain\\A -> App\\Billing\\Api\\B\n  view roles, every kind: expected no objection, got architecture.layer-violation\n", $output);
        self::assertStringContainsString('15 case(s) of 1 expectation(s) judged: 1 expectation(s) not met.', $output);
    }

    /**
     * @param array<string, array<string, mixed>> $rules
     * @param array<string, mixed> $architecture
     */
    private function configure(string $root = '', array $rules = [], string $failOn = 'warning', array $architecture = [], ?string $ordersMode = null): void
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
                        ['name' => 'orders', 'patterns' => ['App\Orders\**'], 'exposes' => ['App\Orders\Port\**']] + ($ordersMode === null ? [] : ['encapsulation' => $ordersMode]),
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

    /** The layer `facts` owns whatever carries the fact, and `plain` owns the rest. */
    private function configureFact(string $criterion, string $type): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['src'], 'fail_on' => 'warning', 'architecture' => ['views' => ['roles' => ['acyclic' => false, 'layers' => [
            ['name' => 'asker', 'patterns' => ['Asker', 'App\Asker']],
            ['name' => 'facts', $criterion => [$type]],
            ['name' => 'plain', 'patterns' => ['**']],
        ], 'allow' => ['asker' => ['plain'], 'facts' => ['plain'], 'plain' => ['facts']]]]]], 10));
    }

    /**
     * Declares one class for each source of declarations, and returns the fact they share.
     *
     * @return array<string, string>
     */
    private function declareEverywhere(string $fact): array
    {
        $type = $fact === 'attribute' ? 'Acme\Log\Mark' : ($fact === 'trait' ? '\Stringable' : 'Acme\Log\\' . ($fact === 'extends' ? 'BaseLogger' : 'Logger'));
        $this->configureFact(['attribute' => 'attributes', 'trait' => 'implements'][$fact] ?? $fact, $type);
        $code = match ($fact) {
            'attribute' => '#[\Acme\Log\Mark] class %s {}',
            'trait' => 'class %s { use \Acme\Log\Text; }',
            default => "class %s {$fact} \\{$type} {}",
        };
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/","Acme\\\\":"src/"}}}');
        file_put_contents('vendor/acme/log/Mark.php', '<?php namespace Acme\Log; #[\Attribute] class Mark {}');
        file_put_contents('vendor/acme/log/Text.php', '<?php namespace Acme\Log; trait Text { public function __toString(): string { return ""; } }');
        if (!is_dir('src/Log')) {
            mkdir('src/Log');
        }
        foreach (['src/Subject.php' => 'App\Subject', 'vendor/acme/log/Subject.php' => 'Acme\Log\Subject', 'src/Log/Fallback.php' => 'Acme\Log\Fallback'] as $file => $class) {
            $at = (int) strrpos($class, '\\');
            file_put_contents($file, \sprintf('<?php namespace %s; ', substr($class, 0, $at)) . \sprintf($code, substr($class, $at + 1)));
        }

        return [['attribute' => 'attributes', 'trait' => 'implements'][$fact] ?? $fact => ltrim($type, '\\')];
    }

    /** @param array<string, string|list<string>>|null $facts */
    private function layerOf(string $class, ?array $facts): string
    {
        return $this->answerFor($class, $facts === null ? [] : [$class => $facts]);
    }

    /**
     * Asks from a class whose own facts are stated, so that the target alone can keep the answer open.
     *
     * @param array<string, array<string, bool|string|list<string>>> $given
     */
    private function answerFor(string $class, array $given): string
    {
        $given = ['Asker' => [], 'App\Contract' => [], ...$given];
        [, $output, $error] = $this->invoke('architecture:test-policy', $this->write([['edge' => 'Asker -> ' . $class, 'kind' => 'new', 'given' => $given, 'expect' => 'architecture.internal-access']]), '--format=json');
        self::assertSame('', $error);
        $report = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        if (isset($report['error'])) {
            self::assertStringContainsString('the facts of this class come from its package', $report['error']);

            return 'refused';
        }
        $actual = $report['failures'][0]['actual'];

        return ['allowed' => 'plain', self::VIOLATION => 'facts'][$actual] ?? $actual;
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
        return $this->json($exit, 'architecture:test-policy', $this->write($entries));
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
