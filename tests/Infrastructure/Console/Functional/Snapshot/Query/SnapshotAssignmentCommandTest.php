<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Snapshot\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\Application\CommandLoading\ProductCommandLoader;
use Qualimetrix\Infrastructure\Console\Refusal\ConsoleExitCode;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotExplainCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(SnapshotAssignmentCommand::class)]
#[CoversClass(SnapshotExplainCommand::class)]
#[CoversClass(QueryAnswer::class)]
final class SnapshotAssignmentCommandTest extends TestCase
{
    private const string ASSIGN = 'snapshot:views:assignment';
    private const string EXPLAIN = 'snapshot:views:explain';
    private const string FOO = 'App\Service\Foo';
    private const string ORDER = 'App\Web\OrderController';
    private const string MIDDLE = 'Vendor\Lib\Middle';
    private const array SERVICE = ['name' => 'service', 'patterns' => ['App\Service\**']];
    private const array OVERLAP = [['name' => 'any-foo', 'patterns' => ['App\**\Foo']], self::SERVICE];
    private const array WEB = ['name' => 'web', 'extends' => ['Vendor\Lib\Base']];
    private const array DOUBTED = ['name' => 'app', 'patterns' => ['App\**'], 'exclude' => ['extends' => ['Vendor\Lib\Base']]];
    private const array REPOS = ['name' => 'repos', 'patterns' => ['App\Web\**']];
    private const array EMPTY_LIST = ['items' => [], 'omitted' => 0];

    private static ?ProductCommandLoader $loader = null;
    private string $root;
    private string $cwd;
    private string $memoryLimit;
    private ?string $missingParent = null;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-view-test-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/project/source', 0o700, true);
        $cwd = getcwd();
        self::assertIsString($cwd);
        $this->cwd = $cwd;
        $this->memoryLimit = (string) \ini_get('memory_limit');
        self::assertTrue(chdir($this->root . '/project'));
        file_put_contents('composer.json', '{}');
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        ini_set('memory_limit', $this->memoryLimit);
        (new Filesystem())->remove($this->root);
    }

    public static function tearDownAfterClass(): void
    {
        self::$loader = null;
    }

    private static function loader(): ProductCommandLoader
    {
        return self::$loader ??= new ProductCommandLoader(static fn() => (new ContainerFactory())->create());
    }

    /** @param class-string $type */
    #[Test]
    #[TestWith([self::ASSIGN, SnapshotAssignmentCommand::class])]
    #[TestWith([self::EXPLAIN, SnapshotExplainCommand::class])]
    public function itLoadsTheRegisteredSnapshotCommands(string $name, string $type): void
    {
        $application = new Application();
        $application->setCommandLoader(self::loader());
        self::assertTrue($application->has($name));
        $command = $application->get($name);
        self::assertInstanceOf($type, $command);
        self::assertSame($name, $command->getName());
        self::assertNotSame('', $command->getDescription());
        self::assertStringContainsString('Manual: qmx man command ' . $name, $command->getHelp());
    }

    #[Test]
    public function itProjectsAllViewsInDeclarationOrderOrOnlyTheRequestedView(): void
    {
        $this->declare(self::FOO);
        $this->views();
        $args = ['class' => 'app\service\foo'];
        $all = $this->json($args);
        $rows = $all['assignments']['items'];
        self::assertSame(0, $all['assignments']['omitted']);
        self::assertSame([self::FOO, self::FOO], array_column($rows, 'fqn'));
        self::assertSame(['roles', 'contexts'], array_column($rows, 'view'));
        self::assertSame('service', $rows[0]['assigned']['layer']);
        self::assertNull($rows[1]['assigned']);
        $selected = $this->json($args + ['--view' => 'contexts']);
        self::assertSame(['items' => [$rows[1]], 'omitted' => 0], $selected['assignments']);
        $text = $this->execute($args)->getDisplay();
        self::assertStringContainsString("\n" . self::FOO . "\n  roles  service  pattern App\Service\**\n  contexts  (no layer)\n", $text);
        $error = $this->refusal($args + ['--view' => 'rols']);
        self::assertStringContainsString('Unknown view', $error);
        self::assertStringContainsString('roles', $error);
    }

    #[Test]
    public function itRefusesAViewWithDifferentCase(): void
    {
        $this->declare(self::FOO);
        $this->views();
        self::assertStringContainsString('Unknown view', $this->refusal(['class' => self::FOO, '--view' => 'Roles']));
        self::assertStringContainsString('Unknown view \roles.', $this->refusal(['class' => self::FOO, '--view' => '\roles']));
    }

    #[Test]
    #[TestWith(['Randomizer', 'Random\Randomizer'])]
    #[TestWith(['DateTime', 'DateTime'])]
    public function itResolvesShortNamesOnlyAmongArchitectureSubjects(string $name, string $builtin): void
    {
        $this->declare('App\\' . $name);
        file_put_contents('source/UsesBuiltin.php', '<?php namespace App; class UsesBuiltin { function run() { new \\' . $builtin . '(); } }');
        $this->layers([['name' => 'app', 'patterns' => ['App\**']]]);
        $answer = $this->inspect($name);
        self::assertSame('App\\' . $name, $answer['assignment']['fqn']);
        self::assertStringContainsString('Unknown class', $this->refusal(['class' => '\\' . $builtin, '--snapshot' => $answer['id']]));
    }

    #[Test]
    #[TestWith(['App\Service\UserService', 'App\Service\UserService'])]
    #[TestWith(['app\service\userservice', 'App\Service\UserService'])]
    #[TestWith(['\App\Service\Foo', self::FOO])]
    #[TestWith(['App\Service\Café', 'App\Service\Café'])]
    public function itUsesTheObservedSpellingAndTheUniqueMatch(string $input, string $declared): void
    {
        $this->declare($declared);
        $this->layers([['name' => 'controller', 'patterns' => ['App\Controller\**']], self::SERVICE]);
        $row = $this->inspect($input)['assignment'];
        self::assertSame($declared, $row['fqn']);
        self::assertSame(self::match('service', 'App\Service\**', 0), $row['assigned']);
        self::assertSame(self::EMPTY_LIST, $row['contendingMatches']);
        self::assertSame(self::EMPTY_LIST, $row['shadowed']);
        self::assertNull($row['shadowedBy']);
        $text = $this->execute(['class' => $input])->getDisplay();
        self::assertStringContainsString("\n" . $declared . "\n  default  service  pattern App\Service\**\n", $text);
        self::assertStringNotContainsString('Diagnostic hint:', $text);
    }

    #[Test]
    public function itAcceptsTheStrictPresetBeforeResolvingAnAssignment(): void
    {
        $this->declare(self::FOO);
        $this->layers([self::SERVICE]);
        $answer = $this->json(['class' => self::FOO, '--preset' => ['strict']]);
        self::assertSame('service', $answer['assignments']['items'][0]['assigned']['layer']);
    }

    #[Test]
    public function itPreservesTheFullAssignmentAndShadowSchemaAndAgreesWithTheRuntimeRegistry(): void
    {
        $this->declare(self::FOO);
        $this->layers(self::OVERLAP);
        $registry = new LayerRegistry([
            new LayerDefinition('any-foo', new MembershipSpec(['App\**\Foo'])),
            new LayerDefinition('service', new MembershipSpec(['App\Service\**'])),
        ]);
        $symbol = SymbolPath::fromClassFqn(self::FOO);
        self::assertSame(['any-foo', 'service'], array_column($registry->resolveAll($symbol), 'layerName'));
        $row = $this->inspect(self::FOO)['assignment'];
        self::assertSame($registry->resolveLayer($symbol), $row['assigned']['layer']);
        self::assertSame([
            'fqn' => self::FOO, 'view' => 'default', 'edgeEndOnly' => false, 'hasLayers' => true, 'provisional' => false,
            'assigned' => self::match('any-foo', 'App\**\Foo', 0),
            'firstEstablished' => 'any-foo',
            'contendingMatches' => self::EMPTY_LIST,
            'shadowed' => ['items' => [self::match('service', 'App\Service\**', 1) + ['exemption' => null]], 'omitted' => 0],
            'shadowedBy' => 'any-foo',
            'undecided' => self::EMPTY_LIST, 'contenders' => self::EMPTY_LIST, 'chainStopsAt' => self::EMPTY_LIST,
            'unansweredExcludes' => self::EMPTY_LIST, 'excluded' => self::EMPTY_LIST,
        ], $row);
        $text = $this->execute(['class' => self::FOO])->getDisplay();
        self::assertStringContainsString("  default  any-foo  pattern App\**\Foo\n    also matches service  pattern App\Service\**  shadowed by any-foo\n", $text);
    }

    #[Test]
    #[TestWith(['GlobalClass'])]
    #[TestWith(['Other\Place\Thing'])]
    public function itSeparatesAnUnassignedDeclarationFromAnUnknownName(string $class): void
    {
        $this->declare($class);
        $this->layers([self::SERVICE]);
        $answer = $this->inspect($class);
        self::assertSame([
            'fqn' => $class, 'view' => 'default', 'edgeEndOnly' => false, 'hasLayers' => true, 'provisional' => false,
            'assigned' => null, 'firstEstablished' => null, 'contendingMatches' => self::EMPTY_LIST,
            'shadowed' => self::EMPTY_LIST, 'shadowedBy' => null,
            'undecided' => self::EMPTY_LIST, 'contenders' => self::EMPTY_LIST, 'chainStopsAt' => self::EMPTY_LIST,
            'unansweredExcludes' => self::EMPTY_LIST, 'excluded' => self::EMPTY_LIST,
        ], $answer['assignment']);
        self::assertSame('DoesNotMatch', $answer['layers']['items'][0]['positive']);
        self::assertStringContainsString("\n" . $class . "\n  default  (no layer)\n", $this->execute(['class' => $class])->getDisplay());
        $error = $this->refusal(['class' => 'Zzz\Nope\Missing']);
        self::assertStringContainsString('Unknown class', $error);
        self::assertStringContainsString($class, $error);
    }

    #[Test]
    public function itAnswersForAnInterfaceTraitAndEnum(): void
    {
        $this->layers([self::SERVICE]);
        file_put_contents('source/Kinds.php', '<?php namespace App\Service; interface Contract {} trait Helper {} enum Mode { case On; }');
        foreach (['Contract', 'Helper', 'Mode'] as $name) {
            $row = $this->inspect('App\\Service\\' . $name)['assignment'];
            self::assertSame('service', $row['assigned']['layer']);
            self::assertFalse($row['edgeEndOnly']);
        }
    }

    #[Test]
    public function itKeepsTheOriginalEdgeOnlyAnswerAfterTheTargetBecomesLocal(): void
    {
        $this->declare('App\Child', 'Vendor\Lib\Thing');
        $this->layers([
            ['name' => 'vendor', 'patterns' => ['Vendor\Lib\**']],
            ['name' => 'specific', 'patterns' => ['Vendor\Lib\Thing']],
        ]);
        $class = 'Vendor\Lib\Thing';
        $before = $this->inspect($class);
        $row = $before['assignment'];
        self::assertSame($class, $row['fqn']);
        self::assertTrue($row['edgeEndOnly']);
        self::assertSame('vendor', $row['assigned']['layer']);
        self::assertSame('specific', $row['shadowed']['items'][0]['layer']);
        $text = $this->execute(['class' => $class])->getDisplay();
        self::assertStringContainsString("  default  vendor  pattern Vendor\Lib\**  edge end only\n    also matches specific  ", $text);
        self::assertStringNotContainsString('architecture.potential-shadow', $text);
        $this->declare($class);
        $after = $this->inspect($class);
        self::assertNotSame($before['id'], $after['id']);
        self::assertFalse($after['assignment']['edgeEndOnly']);
        self::assertSame($row['shadowed'], $after['assignment']['shadowed']);
        $fixed = $this->json(['class' => $class, '--snapshot' => $before['id']]);
        self::assertSame($row, $fixed['assignments']['items'][0]);
        foreach (['--workers' => [], '--config' => false] as $option => $value) {
            $failure = $this->refusal(['class' => $class, '--snapshot' => $before['id'], $option => $value]);
            self::assertStringContainsString($option, $failure);
        }
    }

    #[Test]
    public function itDistinguishesNoViewsFromATemplateWithoutInstances(): void
    {
        $this->declare(self::FOO);
        $this->configure([]);
        $args = ['class' => self::FOO];
        $none = $this->json($args);
        self::assertFalse($none['hasViews']);
        self::assertSame(self::EMPTY_LIST, $none['assignments']);
        self::assertStringContainsString('No views declared.', $this->execute($args)->getDisplay());
        foreach (['default', 'other'] as $view) {
            self::assertStringContainsString('Unknown view', $this->refusal($args + ['--view' => $view]));
        }
        $this->layers([['name' => 'mod-{m}', 'patterns' => ['Missing\{m}\**']]]);
        $empty = $this->inspect(self::FOO);
        self::assertTrue($empty['assignment']['hasLayers']);
        self::assertNull($empty['assignment']['assigned']);
        self::assertSame(['items' => ['mod-{m}'], 'omitted' => 0], $empty['emptyTemplates']);
        self::assertSame(self::EMPTY_LIST, $empty['layers']);
    }

    #[Test]
    public function itExplainsBothSidesAndExposureEvenAfterTheProjectFilesDisappear(): void
    {
        $this->declare(self::FOO);
        $this->layers([[
            'name' => 'service', 'patterns' => ['Other', 'App\Service', 'App\Service'],
            'exclude' => ['suffix' => ['Legacy', 'Foo']], 'exposes' => ['Other', 'App\Service'],
        ], ['name' => 'rest', 'patterns' => ['**']]]);
        $live = $this->json(['class' => self::FOO]);
        (new Filesystem())->remove(['qmx.yaml', 'source', 'composer.json']);
        $input = ['class' => self::FOO, '--view' => 'default', '--snapshot' => $live['id']];
        $fixed = $this->json($input, self::EXPLAIN);
        self::assertSame('fixed snapshot', $fixed['status']);
        self::assertSame($live['assignments']['items'][0], $fixed['assignment']);
        self::assertSame('rest', $fixed['assignment']['assigned']['layer']);
        self::assertSame(['service'], $fixed['assignment']['excluded']['items']);
        $why = $fixed['layers']['items'][0];
        self::assertTrue($why['excluded']);
        self::assertTrue($why['exclusionApplied']);
        self::assertFalse($why['matched']);
        self::assertSame(['DoesNotMatch', 'Matches', 'Matches', 'DoesNotMatch', 'Matches'], array_column($why['alternatives']['items'], 'outcome'));
        self::assertSame(['positive', 'positive', 'positive', 'exclude', 'exclude'], array_column($why['alternatives']['items'], 'side'));
        self::assertSame([0, 1, 2, 0, 1], array_column($why['alternatives']['items'], 'position'));
        self::assertSame([false, true], array_column($why['exposures']['items'], 'matches'));
        $limited = $this->json($input + ['--limit' => '1'], self::EXPLAIN);
        self::assertSame(1, $limited['layers']['omitted']);
        self::assertSame(4, $limited['layers']['items'][0]['alternatives']['omitted']);
        self::assertSame(1, $limited['layers']['items'][0]['exposures']['omitted']);
        $text = $this->execute($input + ['--limit' => '1'], self::EXPLAIN)->getDisplay();
        self::assertStringContainsString('fixed snapshot', $text);
        self::assertStringContainsString(<<<'TEXT'
            service  excluded
              membership (any) matches: does not match pattern Other; also matches pattern App\Service
              exclude (any, applied) matches: also matches suffix Foo
              Truncated: criteria omitted 4; use --limit=5.
              exposes this class: does not match Other
              Truncated: exposure patterns omitted 1; use --limit=2.
            Truncated: layers omitted 1; use --limit=2.
            TEXT, $text);
    }

    #[Test]
    public function itShowsTheTemplateInstanceAnEarlierLayerAbsorbed(): void
    {
        $this->declare('App\Shared\Domain\Money');
        $this->declare('App\Sales\Domain\Order');
        $this->layers([
            ['name' => 'shared', 'patterns' => ['App\Shared\**']],
            ['name' => '{bc}-domain', 'patterns' => ['App\{bc}\Domain\**']],
        ]);
        $text = $this->execute(['class' => 'App\Shared\Domain\Money', '--view' => 'default'], self::EXPLAIN)->getDisplay();
        self::assertStringContainsString(<<<'TEXT'
            App\Shared\Domain\Money
              default  shared  pattern App\Shared\**
            Layer not created: Shared-domain  from {bc}-domain  classes taken by shared
            shared  matches  pattern App\Shared\**
            Sales-domain  from {bc}-domain  does not match  pattern App\Sales\Domain\**
            TEXT, $text);
    }

    #[Test]
    public function itStatesDeclaredExposureEvenWhenTheListIsEmptyOrTheClassStaysPrivate(): void
    {
        $this->declare(self::FOO);
        $this->layers([
            self::SERVICE + ['exposes' => []],
            ['name' => 'rest', 'patterns' => ['**'], 'exposes' => ['App\Api', 'App\Port']],
            ['name' => 'plain', 'patterns' => ['Other']],
        ]);
        $text = $this->execute(['class' => self::FOO, '--view' => 'default'], self::EXPLAIN)->getDisplay();
        self::assertStringContainsString(<<<'TEXT'
            service  matches  pattern App\Service\**
              exposes nothing: closed to every other layer
            rest  matches  pattern **
              does not expose this class: does not match App\Api, App\Port
            plain  does not match  pattern Other
            TEXT, $text);
    }

    #[Test]
    public function itSeparatesUndecidedMembershipFromAnAnsweredNonMatch(): void
    {
        $this->declare(self::ORDER, self::MIDDLE);
        $this->declare('App\Web\Plain');
        $this->layers([self::WEB, ['name' => 'elsewhere', 'patterns' => ['App\Other\**']]]);
        $unknown = $this->inspect(self::ORDER);
        self::assertNull($unknown['assignment']['assigned']);
        self::assertSame(['web'], $unknown['assignment']['undecided']['items']);
        self::assertSame([self::MIDDLE], $unknown['assignment']['chainStopsAt']['items']);
        self::assertSame('Undecidable', $unknown['layers']['items'][0]['positive']);
        $text = $this->execute(['class' => self::ORDER])->getDisplay();
        self::assertStringContainsString("  default  (no layer)\n    undecided layers: web\n    possible owners: web\n    chain stops at: Vendor\Lib\Middle\n", $text);
        self::assertStringNotContainsString('catch-all', $text);
        $plain = $this->inspect('App\Web\Plain');
        self::assertNull($plain['assignment']['assigned']);
        self::assertSame(self::EMPTY_LIST, $plain['assignment']['undecided']);
        self::assertSame(self::EMPTY_LIST, $plain['assignment']['chainStopsAt']);
        self::assertSame('DoesNotMatch', $plain['layers']['items'][0]['positive']);
    }

    #[Test]
    public function itOnlyDoubtsAnEstablishedAssignmentForEarlierUnansweredLayers(): void
    {
        $this->declare(self::ORDER, self::MIDDLE);
        $catch = ['name' => 'catch-all', 'patterns' => ['App\Web\**']];
        $this->layers([self::WEB, $catch]);
        $row = $this->inspect(self::ORDER)['assignment'];
        self::assertSame('catch-all', $row['assigned']['layer']);
        self::assertSame(['web'], $row['undecided']['items']);
        self::assertSame(['web', 'catch-all'], $row['contenders']['items']);
        self::assertSame([self::MIDDLE], $row['chainStopsAt']['items']);
        $this->layers([$catch, self::WEB]);
        $answer = $this->inspect(self::ORDER);
        self::assertSame('catch-all', $answer['assignment']['assigned']['layer']);
        self::assertSame(self::EMPTY_LIST, $answer['assignment']['undecided']);
        self::assertSame(self::EMPTY_LIST, $answer['assignment']['chainStopsAt']);
        self::assertSame('Undecidable', $answer['layers']['items'][1]['positive']);
    }

    #[Test]
    public function itRetainsTheSoleMatchWithAnUnansweredExclusion(): void
    {
        $this->declare(self::ORDER, self::MIDDLE);
        $this->layers([self::DOUBTED]);
        $answer = $this->inspect(self::ORDER);
        $row = $answer['assignment'];
        self::assertSame('app', $row['assigned']['layer']);
        self::assertNull($row['firstEstablished']);
        self::assertSame(['app'], $row['undecided']['items']);
        self::assertSame(['app'], $row['contenders']['items']);
        self::assertSame([self::MIDDLE], $row['chainStopsAt']['items']);
        self::assertTrue($answer['layers']['items'][0]['matched']);
        self::assertSame('Undecidable', $answer['layers']['items'][0]['exclusion']);
        self::assertStringContainsString(
            '    no layer is established: every match has an unanswered exclude',
            $this->execute(['class' => self::ORDER])->getDisplay(),
        );
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itNamesOnlyShadowsThatHoldWhateverAnUnansweredExcludeAnswers(bool $withLegacy): void
    {
        $this->declare(self::ORDER, self::MIDDLE);
        $layers = [self::DOUBTED, self::REPOS];
        if ($withLegacy) {
            $layers[] = ['name' => 'legacy', 'patterns' => [self::ORDER]];
        }
        $this->layers($layers);
        $answer = $this->inspect(self::ORDER);
        $row = $answer['assignment'];
        self::assertSame('app', $row['assigned']['layer']);
        self::assertSame('repos', $row['firstEstablished']);
        self::assertSame(['app'], $row['undecided']['items']);
        self::assertSame(['app'], $row['unansweredExcludes']['items']);
        self::assertSame([self::MIDDLE], $row['chainStopsAt']['items']);
        self::assertSame(['app', 'repos'], $row['contenders']['items']);
        self::assertSame('Undecidable', $answer['layers']['items'][0]['exclusion']);
        self::assertSame($withLegacy ? 'repos' : null, $row['shadowedBy']);
        self::assertSame($withLegacy ? [self::match('legacy', self::ORDER, 2) + ['exemption' => null]] : [], $row['shadowed']['items']);
        $text = $this->execute(['class' => self::ORDER])->getDisplay();
        self::assertStringContainsString('    first established layer: repos', $text);
        self::assertStringContainsString('    unanswered excludes: app', $text);
        self::assertSame($withLegacy ? 1 : 0, substr_count($text, 'shadowed by repos'));
        self::assertSame($withLegacy, str_contains($text, 'position 2  shadowed by repos'));
    }

    #[Test]
    public function itKeepsALaterMatchWithAnUnansweredExcludeOutOfTheShadowList(): void
    {
        $this->declare(self::ORDER, self::MIDDLE);
        $this->layers([self::REPOS, self::DOUBTED]);
        $row = $this->inspect(self::ORDER)['assignment'];
        self::assertSame('repos', $row['assigned']['layer']);
        self::assertSame(self::EMPTY_LIST, $row['contenders']);
        self::assertSame(self::EMPTY_LIST, $row['shadowed']);
        self::assertNull($row['shadowedBy']);
        self::assertSame([self::match('app', 'App\**', 1)], $row['contendingMatches']['items']);
        self::assertSame(['app'], $row['unansweredExcludes']['items']);
        $text = $this->execute(['class' => self::ORDER])->getDisplay();
        self::assertStringContainsString('    also matches app  pattern App\**', $text);
        self::assertStringNotContainsString('architecture.potential-shadow', $text);
    }

    #[Test]
    public function itListsEveryContendingMatchWithItsCriteriaBeforeTheShadow(): void
    {
        $this->declare(self::ORDER, self::MIDDLE);
        $this->layers([
            ['name' => 'hand', 'implements' => ['App\Contracts\Handler']],
            self::DOUBTED,
            ['name' => 'repo2', 'patterns' => [self::ORDER], 'exclude' => ['implements' => ['Some\Iface']]],
            self::REPOS,
            ['name' => 'legacy', 'patterns' => ['App\Web\Order*']],
        ]);
        $row = $this->inspect(self::ORDER)['assignment'];
        self::assertSame('app', $row['assigned']['layer']);
        self::assertSame(['hand', 'app', 'repo2', 'repos'], $row['contenders']['items']);
        self::assertSame([self::match('repo2', self::ORDER, 1), self::match('repos', 'App\Web\**', 2)], $row['contendingMatches']['items']);
        self::assertSame('repos', $row['shadowedBy']);
        self::assertSame([self::match('legacy', 'App\Web\Order*', 3) + ['exemption' => null]], $row['shadowed']['items']);
        $text = $this->execute(['class' => self::ORDER])->getDisplay();
        self::assertStringContainsString('    also matches repo2  pattern App\Web\OrderController', $text);
    }

    #[Test]
    public function itPreservesTheReceivesWhatItLeavesExemption(): void
    {
        $this->declare('App\Current');
        $this->layers([
            ['name' => 'preferred', 'patterns' => ['App\**'], 'exclude' => ['suffix' => ['Legacy']]],
            ['name' => 'remainder', 'patterns' => ['App\**']],
        ]);
        $row = $this->inspect('App\Current')['assignment'];
        self::assertSame('receives-what-it-leaves', $row['shadowed']['items'][0]['exemption']);
        $text = $this->execute(['class' => 'App\Current'])->getDisplay();
        self::assertStringContainsString('receives-what-it-leaves', $text);
        self::assertStringNotContainsString('architecture.potential-shadow', $text);
    }

    #[Test]
    #[TestWith(['enabled'])]
    #[TestWith(['declaration-disabled'])]
    #[TestWith(['all-disabled'])]
    public function itReportsTheSameMatchesAndExemptionsIndependentlyOfRuleSelection(string $selection): void
    {
        $this->declare(self::FOO);
        $rules = [];
        if ($selection === 'all-disabled') {
            foreach (ArchitectureChannels::PRODUCERS as $producer) {
                $rules[$producer] = $producer === ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME ? ['mode' => 'ignore'] : ['enabled' => false];
            }
        } elseif ($selection === 'declaration-disabled') {
            $rules['architecture.layer-declaration'] = ['enabled' => false];
        }
        $this->layers([self::SERVICE, ['name' => 'specific', 'patterns' => [self::FOO]], ['name' => 'all', 'patterns' => ['**']]], ['rules' => $rules]);
        $row = $this->inspect(self::FOO)['assignment'];
        self::assertSame('service', $row['assigned']['layer']);
        self::assertSame('service', $row['shadowedBy']);
        self::assertSame([
            self::match('specific', self::FOO, 1) + ['exemption' => null],
            self::match('all', '**', 2) + ['exemption' => 'narrower-declared-first'],
        ], $row['shadowed']['items']);
        $text = $this->execute(['class' => self::FOO])->getDisplay();
        self::assertStringContainsString('    also matches specific  ', $text);
        self::assertStringContainsString('  exempt: narrower-declared-first', $text);
        self::assertStringNotContainsString('architecture.potential-shadow', $text);
        self::assertStringContainsString('Unknown class', $this->refusal(['class' => 'Missing']));
    }

    #[Test]
    public function itExcludesConfiguredAndGeneratedFilesBeforeExpandingTemplates(): void
    {
        $this->declare(self::FOO);
        mkdir('source/Excluded');
        file_put_contents('source/Excluded/Bar.php', '<?php namespace App\Excluded; class Bar {}');
        file_put_contents('source/Gen.php', "<?php\n// @generated by tests\nnamespace App\\Generated;\nclass Gen {}");
        $this->layers([['name' => 'mod-{module}', 'patterns' => ['App\{module}\**']]], ['exclude' => [['subtree' => 'source/Excluded']]]);
        $answer = $this->inspect(self::FOO);
        self::assertSame('mod-Service', $answer['assignment']['assigned']['layer']);
        self::assertSame(['mod-Service'], array_column($answer['layers']['items'], 'layer'));
        foreach (['App\Excluded\Bar', 'App\Generated\Gen'] as $name) {
            $error = $this->refusal(['class' => $name]);
            self::assertStringContainsString('Unknown class', $error);
            self::assertStringNotContainsString('mod-Excluded', $error);
            self::assertStringNotContainsString('mod-Generated', $error);
        }
        file_put_contents('qmx.yaml', "\ninclude_generated: true\n", \FILE_APPEND);
        self::assertSame('mod-Generated', $this->inspect('App\Generated\Gen')['assignment']['assigned']['layer']);
    }

    #[Test]
    public function itAppliesTheConfiguredMemoryLimitDuringLivePreflight(): void
    {
        self::assertNotSame('513M', \ini_get('memory_limit'));
        $this->declare(self::FOO);
        $this->configure(['memory_limit' => '513M']);
        $this->execute(['class' => self::FOO]);
        self::assertSame('513M', \ini_get('memory_limit'));
    }

    #[Test]
    #[TestWith(['computed'])]
    #[TestWith(['health.complexity'])]
    #[TestWith(['health.*'])]
    #[TestWith(['computed.stale'])]
    public function itValidatesComputedSelectorsBeforeResolvingAssignments(string $selector): void
    {
        $this->declare(self::FOO);
        $this->layers([self::SERVICE], [
            'computed_metrics' => ['computed.local' => ['formula' => '1', 'levels' => ['class']]],
            'only_rules' => [$selector],
        ]);
        if ($selector === 'computed.stale') {
            $tester = $this->execute(['class' => self::FOO], exit: 3);
            self::assertSame('', $tester->getDisplay());
            self::assertStringContainsString('does not match any registered', $tester->getErrorOutput());

            return;
        }
        self::assertSame('service', $this->inspect(self::FOO)['assignment']['assigned']['layer']);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(["   \t  "])]
    public function itRefusesAnExplicitEmptyClassIncludingUnderQuiet(string $name): void
    {
        $args = ['class' => $name];
        $tester = $this->execute($args, exit: 3, verbosity: OutputInterface::VERBOSITY_QUIET);
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('cannot be empty', $tester->getErrorOutput());
        self::assertStringContainsString('cannot be empty', $this->refusal($args));
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
    }

    #[Test]
    #[TestWith(['App\Service Foo'])]
    #[TestWith(['App\Service-Foo'])]
    public function itJudgesNonEmptyNamesAgainstObservedFacts(string $class): void
    {
        $this->declare(self::FOO);
        $this->layers([self::SERVICE]);
        $error = $this->refusal(['class' => $class]);
        self::assertStringContainsString('Unknown class', $error);
        self::assertStringContainsString(self::FOO, $error);
        self::assertStringNotContainsString('not a valid PHP', $error);
        self::assertStringNotContainsString('whitespace', $error);
    }

    #[Test]
    public function itKeepsUnknownNameRefusalsIdenticalWithALeadingBackslashAndVisibleUnderQuiet(): void
    {
        $this->declare(self::FOO);
        $this->layers([self::SERVICE]);
        $bare = $this->execute(['class' => 'Zzz\Nope\Missing'], exit: 3);
        $prefixed = $this->execute(['class' => '\Zzz\Nope\Missing'], exit: 3, verbosity: OutputInterface::VERBOSITY_QUIET);
        self::assertSame('', $bare->getDisplay());
        self::assertSame('', $prefixed->getDisplay());
        self::assertSame($bare->getErrorOutput(), $prefixed->getErrorOutput());
        self::assertStringContainsString('Configuration error:', $bare->getErrorOutput());
        self::assertStringContainsString('Unknown class', $bare->getErrorOutput());
        self::assertStringNotContainsString('(no layer)', $bare->getErrorOutput());
        self::assertStringContainsString('Zzz\Nope\Missing', $bare->getErrorOutput());
    }

    #[Test]
    public function itNamesTheUnknownSubjectInTheJsonRefusal(): void
    {
        $this->declare(self::FOO);
        $this->layers([self::SERVICE]);
        self::assertStringContainsString('Zzz\Nope\Missing', $this->refusal(['class' => 'Zzz\Nope\Missing']));
    }

    #[Test]
    #[TestWith([OutputInterface::VERBOSITY_NORMAL])]
    #[TestWith([OutputInterface::VERBOSITY_QUIET])]
    public function itRefusesUnknownFormatsBeforeResolvingTheSubject(int $verbosity): void
    {
        $tester = $this->execute(['class' => self::FOO, '--format' => 'yaml'], exit: 3, verbosity: $verbosity);
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Expected --format=text or --format=json', $tester->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
    }

    #[Test]
    public function itRefusesAMissingConfigurationInBothFormats(): void
    {
        $args = ['class' => self::FOO, '--config' => 'does-not-exist.yaml'];
        $tester = $this->execute($args, exit: 3);
        self::assertSame('', $tester->getDisplay());
        foreach ([$tester->getErrorOutput(), $this->refusal($args)] as $error) {
            self::assertStringContainsString('Configuration error:', $error);
            self::assertStringContainsString('does-not-exist.yaml', $error);
        }
    }

    #[Test]
    #[TestWith([self::FOO])]
    #[TestWith(['Other\Thing'])]
    public function itKeepsTheDocumentationPointerInSuccessfulTextReportsOnly(string $class): void
    {
        $this->declare($class);
        $this->layers([self::SERVICE]);
        $args = ['class' => $class];
        $json = $this->json($args);
        self::assertSame(ProductIdentity::docsUrl(), $json['meta']['docs']);
        $fixed = $args + ['--snapshot' => $json['id']];
        $default = $this->execute($fixed)->getDisplay();
        $explicit = $this->execute($fixed + ['--format' => 'text'])->getDisplay();
        // The age on the status line may advance between invocations.
        self::assertSame(explode("\n", $default, 2)[1], explode("\n", $explicit, 2)[1]);
        self::assertStringNotContainsString('{', $default);
        self::assertSame(1, substr_count($default, ProductIdentity::pointerText()));
    }

    /**
     * Compare the complete assignment from a live question with the explanation from its exact snapshot.
     *
     * @return array<string,mixed>
     */
    private function inspect(string $class): array
    {
        $args = ['class' => $class, '--view' => 'default'];
        $live = $this->json($args);
        self::assertTrue($live['hasViews']);
        self::assertSame(0, $live['assignments']['omitted']);
        self::assertCount(1, $live['assignments']['items']);
        $fixed = $this->json($args + ['--snapshot' => $live['id']], self::EXPLAIN);
        self::assertSame($live['id'], $fixed['id']);
        self::assertSame('fixed snapshot', $fixed['status']);
        self::assertSame($live['assignments']['items'][0], $fixed['assignment']);
        self::assertSame(0, $fixed['layers']['omitted']);

        return $fixed;
    }

    /** @param array<string,mixed> $input */
    private function refusal(array $input): string
    {
        $tester = $this->execute($input + ['--format' => 'json'], exit: ConsoleExitCode::Refusal->value);
        $payload = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(3, $payload['exit_code']);
        self::assertIsString($payload['error']);
        self::assertArrayNotHasKey('assignments', $payload);
        self::assertArrayNotHasKey('assignment', $payload);

        return $payload['error'];
    }

    /**
     * @param array<string,mixed> $input
     *
     * @return array<string,mixed>
     */
    private function json(array $input, string $command = self::ASSIGN): array
    {
        $output = $this->execute($input + ['--format' => 'json'], $command)->getDisplay();
        self::assertStringNotContainsString('Manual:', $output);
        self::assertStringNotContainsString($this->root, $output);
        $data = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data['meta']);
        self::assertIsString($data['id']);
        self::assertContains($data['status'], ['fresh', 'refreshed', 'fixed snapshot']);
        self::assertTrue($data['complete']);

        return $data;
    }

    /** @param array<string,mixed> $input */
    private function execute(array $input, string $command = self::ASSIGN, int $exit = 0, int $verbosity = OutputInterface::VERBOSITY_NORMAL): CommandTester
    {
        $loader = self::loader();
        $loader->manifestSnapshot()->beginInvocation();
        $tester = new CommandTester($loader->get($command));
        $input['--cache-dir'] = $this->root . '/cache';
        $actual = $tester->execute($input, ['capture_stderr_separately' => true, 'verbosity' => $verbosity]);
        self::assertSame($exit, $actual, $tester->getDisplay() . $tester->getErrorOutput());
        if ($exit === 0 && $this->missingParent !== null && !isset($input['--snapshot']) && $tester->getErrorOutput() !== '') {
            // Live analysis may report missing DIT and scope evidence only on stderr.
            self::assertMatchesRegularExpression(
                '/^\[\d\d:\d\d:\d\d\] \[WARNING\] DIT: 1 incomplete inheritance chain\(s\) publish DIT lower bounds; design\.dit-unresolved: '
                . preg_quote($this->missingParent, '/') . ' \(source could not be placed or read\)\.\R'
                . '(?:\[\d\d:\d\d:\d\d\] \[WARNING\] Architecture unmatched type names were not judged: project scope is narrowed by unknown-universe\.\R)?\z/',
                $tester->getErrorOutput(),
            );
        } elseif ($exit === 0) {
            self::assertSame('', $tester->getErrorOutput());
        }

        return $tester;
    }

    /** @return array<string,mixed> */
    private static function match(string $layer, string $pattern, int $position): array
    {
        return [
            'layer' => $layer, 'position' => $position,
            'criteria' => ['items' => [['kind' => 'pattern', 'value' => $pattern]], 'omitted' => 0],
        ];
    }

    private function views(): void
    {
        $this->configure(['architecture' => ['views' => [
            'roles' => ['layers' => [self::SERVICE]],
            'contexts' => ['layers' => [['name' => 'service', 'patterns' => ['Other\**']]]],
        ]]]);
    }

    /**
     * @param list<array<string,mixed>> $layers
     * @param array<string,mixed> $options
     */
    private function layers(array $layers, array $options = []): void
    {
        $this->configure(['architecture' => ['layers' => $layers]] + $options);
    }

    /** @param array<string,mixed> $options */
    private function configure(array $options): void
    {
        file_put_contents('qmx.yaml', Yaml::dump(['paths' => ['source'], 'parallel' => ['workers' => 0]] + $options, 10));
    }

    private function declare(string $fqn, ?string $parent = null): void
    {
        if ($parent !== null || $this->missingParent === $fqn) {
            $this->missingParent = $parent;
        }
        $symbol = SymbolPath::fromClassFqn($fqn);
        $namespace = $symbol->namespace === null || $symbol->namespace === '' ? '' : "namespace {$symbol->namespace};";
        $extends = $parent === null ? '' : " extends \\{$parent}";
        file_put_contents('source/' . str_replace('\\', '_', $fqn) . '.php', "<?php\n{$namespace}\nfinal class {$symbol->type}{$extends} {}\n");
    }
}
