<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;
use Qualimetrix\Analysis\Snapshot\Query\Diff\ChangePreview;
use Qualimetrix\Analysis\Snapshot\Query\Diff\DiffOperand;
use Qualimetrix\Analysis\Snapshot\Query\Diff\EntryDiff;
use Qualimetrix\Analysis\Snapshot\Query\Diff\RowDiff;
use Qualimetrix\Analysis\Snapshot\Query\Diff\SnapshotDiff;
use Qualimetrix\Analysis\Snapshot\Query\Diff\ViewMembership;
use Qualimetrix\Analysis\Snapshot\Query\Diff\ViewPolicy;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;
use WeakReference;

#[CoversClass(SnapshotDiff::class)]
#[CoversClass(ChangePreview::class)]
#[CoversClass(EntryDiff::class)]
#[CoversClass(DiffOperand::class)]
#[CoversClass(RowDiff::class)]
#[CoversClass(ViewMembership::class)]
#[CoversClass(ViewPolicy::class)]
final class SnapshotDiffTest extends TestCase
{
    private const array SECTIONS = ['dependencies', 'declarations', 'nodes', 'coverage', 'policy', 'expansion', 'membership', 'exposes'];
    private string $root;
    private InstallLimits $limits;
    private CaptureInvocation $invocation;

    protected function setUp(): void
    {
        if (!\extension_loaded('sqlite3')) {
            self::markTestSkipped('Requires ext-sqlite3.');
        }
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-diff-' . bin2hex(random_bytes(10));
        mkdir($this->root . '/src', 0o700, true);
        mkdir($this->root . '/lib');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}}}');
        $this->limits = new InstallLimits(100_000, 10_000_000, 1_000_000);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            (new Filesystem())->remove([$this->root, $this->root . '-cache']);
        }
    }

    #[Test]
    public function itReleasesBothGraphsBeforeComparingViewEvidence(): void
    {
        $graphs = [];
        $views = $this->createMock(AssignmentRead::class);
        $views->expects(self::atLeastOnce())->method('viewNames')->willReturnCallback(static function () use (&$graphs): array {
            self::assertCount(2, $graphs);
            foreach ($graphs as $graph) {
                self::assertNull($graph->get());
            }

            return [];
        });
        $operand = function (string $source) use (&$graphs, $views): DiffOperand {
            $snapshot = $this->load($source);
            $graphs[] = WeakReference::create($snapshot->input);

            return new DiffOperand(
                $snapshot->publication,
                $snapshot->scope,
                $snapshot->roster,
                $snapshot->input,
                $snapshot->statusByFold,
                $views,
            );
        };
        $result = SnapshotDiff::compare($operand('<?php class A {}'), $operand('<?php class B {}'), 1);
        self::assertSame('A', $result['declarations']['removed'][0]['name']);
        self::assertSame('B', $result['declarations']['added'][0]['name']);
    }

    #[Test]
    public function itPropagatesTheSameBudgetRefusalThroughoutComparison(): void
    {
        $before = $this->load('<?php class A extends Missing {}', [
            'entry_points' => [['suffix' => ['A']]],
            'layers' => [
                ['name' => 'parents', 'extends' => ['Lib\Base']],
                ['name' => 'fallback', 'patterns' => ['**']],
            ],
        ]);
        $after = $this->load('<?php class B {}');
        foreach ([
            [DiffOperand::class, 'dependencies'],
            [DiffOperand::class, 'declarations'],
            [DiffOperand::class, 'nodes'],
            [SnapshotDiff::class, 'coverage'],
            [ViewPolicy::class, 'declared'],
            [ViewPolicy::class, 'expansion'],
            [ViewMembership::class, 'surfaces'],
            [ViewMembership::class, 'rows'],
            [ChangePreview::class, 'merge'],
            [EntryDiff::class, 'criteria'],
            [EntryDiff::class, 'changed'],
        ] as [$owner, $method]) {
            $failure = new RuntimeException($owner . '::' . $method);
            $checkpoint = static function (int $bytes) use ($failure, $owner, $method): void {
                if ($bytes > 0) {
                    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                        if (($frame['class'] ?? null) === $owner && $frame['function'] === $method) {
                            throw $failure;
                        }
                    }
                }
            };
            try {
                SnapshotDiff::compare($before, $after, 1, $checkpoint);
                self::fail('Missing allocation check in ' . $failure->getMessage());
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            }
        }
    }

    #[Test]
    public function itComparesPhysicalSitesAndCoverageEvenWithoutViews(): void
    {
        $before = $this->load(<<<'PHP'
            <?php
            #[Marker] class A {
                public ?B $b;
                function go() { new C(); new C(); new C(); }
            }
            class Isolate {}
            PHP);
        file_put_contents($this->root . '/src/Bad.php', '<?php class Invalid {');
        $after = $this->load(<<<'PHP'
            <?php
            class A { #[Marker]
                public B $b;
                function go() { new C(); }
            }
            interface Other {}
            PHP);
        (new Filesystem())->remove($this->root);
        $diff = SnapshotDiff::compare($before, $after, 100);
        $removed = $diff['dependencies']['removed'];
        $added = $diff['dependencies']['added'];
        $sites = array_values(array_filter($removed, static fn(array $row): bool => $row['target'] === 'C'));
        self::assertCount(2, $sites);
        self::assertSame($sites[0], $sites[1]);
        self::assertSame('src/A.php', $sites[0]['file']);
        self::assertSame(4, $sites[0]['line']);
        self::assertContains('nullable', array_column($removed, 'shape'));
        self::assertContains('single', array_column($added, 'shape'));
        self::assertContains('class_header', array_column($removed, 'attributeSite'));
        self::assertContains('property', array_column($added, 'attributeSite'));
        self::assertSame(['Isolate'], array_column($diff['declarations']['removed'], 'name'));
        self::assertSame('interface', $diff['declarations']['added'][0]['kind']);
        self::assertSame(6, $diff['declarations']['added'][0]['line']);
        self::assertSame(['Isolate'], array_column($diff['nodes']['removed'], 'name'));
        self::assertTrue($diff['before']['complete']);
        self::assertFalse($diff['after']['complete']);
        self::assertSame([['file' => 'src/Bad.php', 'status' => 'failed', 'failure' => 'parse']], $diff['coverage']['added']);
        self::assertSame([], $diff['membership']['added']);
        self::assertStringNotContainsString($this->root, var_export($diff, true));
        $this->assertBounded($before, $after);
    }

    #[Test]
    public function itKeepsByteSpellingsAndPhysicalSourceOrdinals(): void
    {
        $first = '<?php class Same { function go() { new X(); } }';
        $before = $this->load($first . ' class Same { function go() { new X(); } }');
        $after = $this->load($first . " class Raw\xff {}");
        $diff = SnapshotDiff::compare($before, $after, 10);
        self::assertSame([1], array_column($diff['dependencies']['removed'], 'ordinal'));
        self::assertSame([1], array_column($diff['declarations']['removed'], 'ordinal'));
        self::assertSame(["Raw\xff"], array_column($diff['declarations']['added'], 'name'));
        self::assertSame(["Raw\xff"], array_column($diff['nodes']['added'], 'name'));
    }

    #[Test]
    public function itComparesChangedRootsWithoutPublishingTheirPaths(): void
    {
        $source = '<?php class Same {}';
        $before = $this->load($source);
        $after = $this->load($source, path: '/src/A.php');
        $diff = SnapshotDiff::compare($before, $after, 1);
        self::assertTrue($diff['scopeChanged']);
        self::assertSame([], $diff['coverage']['added']);
        self::assertSame([], $diff['coverage']['removed']);
        self::assertStringNotContainsString($this->root, var_export($diff, true));
    }

    #[Test]
    public function itSeparatesGraphSpellingAndResolutionFromTheWrittenOccurrence(): void
    {
        $source = '<?php class A extends Lib\Base {}';
        $before = $this->load($source);
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class BASE {}');
        $after = $this->load($source);
        $diff = SnapshotDiff::compare($before, $after, 5);
        self::assertSame([['name' => 'Lib\Base', 'status' => 'unresolved']], $diff['nodes']['removed']);
        self::assertSame([['name' => 'Lib\BASE', 'status' => 'external']], $diff['nodes']['added']);
        self::assertSame([], $diff['dependencies']['added']);
        self::assertSame([], $diff['dependencies']['removed']);
    }

    #[Test]
    public function itIgnoresReorderedSameSiteDeclarationsAndBoundsBothDirections(): void
    {
        $before = $this->load('<?php class A {} class B {}');
        $after = $this->load('<?php class B {} class A {}');
        $diff = SnapshotDiff::compare($before, $after, 1);
        foreach (self::SECTIONS as $section) {
            self::assertSame(['added' => [], 'removed' => [], 'omitted' => ['added' => 0, 'removed' => 0]], $diff[$section]);
        }
        $this->expectException(InvalidArgumentException::class);
        SnapshotDiff::compare($before, $after, 0);
    }

    #[Test]
    public function itComparesEncapsulationOfTemplatesAndInstancesWithoutChangingMembership(): void
    {
        $source = '<?php namespace App\Web; class Api {} class Hidden {}';
        $layer = ['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exposes' => ['App\{m}\Api']];
        $before = $this->load($source, ['layers' => [$layer + ['encapsulation' => 'signature']]]);
        $after = $this->load($source, ['layers' => [$layer + ['encapsulation' => 'strict']]]);
        $diff = SnapshotDiff::compare($before, $after, 10);
        foreach (['policy' => 'entries[0]', 'expansion' => 'layers[0]'] as $section => $field) {
            self::assertSame([$field . '.encapsulation'], array_column($diff[$section]['added'], 'field'));
            self::assertSame(['signature'], array_column($diff[$section]['removed'], 'value'));
            self::assertSame(['strict'], array_column($diff[$section]['added'], 'value'));
        }
        self::assertSame(RowDiff::EMPTY, $diff['membership']);
        self::assertSame(RowDiff::EMPTY, $diff['exposes']);
    }

    #[Test]
    public function itDistinguishesAnExactClassFromASubtreeInDeclaredAndExpandedExposure(): void
    {
        $source = '<?php namespace App\Billing; class Invoice {} namespace App\Billing\Invoice; class Internal {}';
        $layer = ['name' => 'module-{m}', 'patterns' => ['App\{m}\**']];
        $bare = 'App\Billing\Invoice';
        $exact = 'class(App\Billing\Invoice)';
        $before = $this->load($source, ['layers' => [$layer + ['exposes' => [$bare]]]]);
        $after = $this->load($source, ['layers' => [$layer + ['exposes' => [$exact]]]]);
        $diff = SnapshotDiff::compare($before, $after, 10);
        foreach (['policy' => 'entries[0]', 'expansion' => 'layers[0]'] as $section => $field) {
            self::assertSame([$field . '.exposes[0]'], array_column($diff[$section]['added'], 'field'));
            self::assertSame([$bare], array_column($diff[$section]['removed'], 'value'));
            self::assertSame([$exact], array_column($diff[$section]['added'], 'value'));
        }
        self::assertSame(RowDiff::EMPTY, $diff['membership']);
        self::assertSame(['App\Billing\Invoice\Internal'], array_column($diff['exposes']['removed'], 'name'));
        self::assertSame([], $diff['exposes']['added']);
    }

    #[Test]
    public function itReportsTheOwnedPublicSurfaceAndEmptyTemplatesAcrossConfigurationChanges(): void
    {
        $source = '<?php namespace App; class A {} class B {}';
        $layers = [
            ['name' => 'empty-{m}', 'patterns' => ['Other\{m}\**']],
            ['name' => 'api', 'patterns' => ['App\**'], 'exposes' => ['App\A']],
            ['name' => 'fallback', 'patterns' => ['**']],
        ];
        $before = $this->load($source, ['views' => ['roles' => ['layers' => $layers]]]);
        $layers[0]['exposes'] = [];
        $layers[1]['exposes'] = ['App\B'];
        $layers[1]['exclude'] = ['patterns' => ['App\A']];
        $after = $this->load($source, ['views' => ['roles' => ['layers' => $layers]]]);
        $diff = SnapshotDiff::compare($before, $after, 100);
        self::assertTrue($diff['scopeChanged']);
        self::assertTrue($diff['configurationChanged']);
        self::assertContains('empty-{m}', array_column($diff['policy']['added'], 'layer'));
        self::assertContains('entries[1].exposes[0]', array_column($diff['policy']['added'], 'field'));
        self::assertSame([], $diff['expansion']['added']);
        self::assertSame(['api'], array_column($diff['membership']['removed'], 'layer'));
        self::assertSame(['fallback'], array_column($diff['membership']['added'], 'layer'));
        self::assertSame([null], array_column($diff['membership']['added'], 'contender'));
        self::assertSame(['roles'], array_column($diff['membership']['added'], 'view'));
        self::assertSame(['App\A'], array_column($diff['exposes']['removed'], 'name'));
        self::assertSame(['App\A', 'App\B'], array_column($diff['exposes']['added'], 'name'));
        $this->assertBounded($before, $after);
    }

    #[Test]
    public function itReportsLostContendersWhileTheSelectedLayerRemainsUncertain(): void
    {
        $architecture = ['views' => ['roles' => ['layers' => [
            ['name' => 'parents', 'extends' => ['Lib\Base']],
            ['name' => 'interfaces', 'implements' => ['Lib\Port']],
            ['name' => 'fallback', 'patterns' => ['**']],
        ]]]];
        $before = $this->load('<?php class A extends Missing {}', $architecture);
        $after = $this->load('<?php class A implements Missing {}', $architecture);
        $diff = SnapshotDiff::compare($before, $after, 10);
        $owner = ['view' => 'roles', 'name' => 'A', 'layer' => 'fallback', 'edgeEndOnly' => false, 'uncertain' => true];
        self::assertSame([$owner + ['contender' => 'parents']], $diff['membership']['removed']);
        self::assertSame([], $diff['membership']['added']);
        self::assertSame(RowDiff::EMPTY, $diff['exposes']);

        $empty = $this->load('<?php class A extends Missing {}');
        $added = SnapshotDiff::compare($empty, $before, 10);
        $rows = array_filter($added['membership']['added'], static fn(array $row): bool => $row['name'] === 'A');
        self::assertSame([null, 'fallback', 'interfaces', 'parents'], array_column($rows, 'contender'));
        self::assertSame([$owner], $added['exposes']['added']);
        $this->assertBounded($empty, $before);
    }

    #[Test]
    public function itKeepsDuplicatePermissionAndCriteriaPositionsAcrossViews(): void
    {
        $layers = [
            ['name' => 'api', 'suffix' => ['Api', 'Api']],
            ['name' => 'rest', 'patterns' => ['**']],
        ];
        $roles = ['layers' => $layers, 'allow' => ['api' => [['target' => 'rest', 'relations' => ['extends']]]]];
        $source = '<?php class Api {} class Service {}';
        $before = $this->load($source, ['views' => ['roles' => $roles, 'stable' => ['layers' => $layers]]]);
        $roles['layers'][0]['suffix'] = ['Api'];
        $roles['allow']['api'][0]['relations'] = ['implements'];
        $after = $this->load($source, ['views' => ['roles' => $roles, 'stable' => ['layers' => $layers]]]);
        $diff = SnapshotDiff::compare($before, $after, 20);
        self::assertSame(['roles', 'roles'], array_column($diff['policy']['removed'], 'view'));
        self::assertContains('entries[0].membership.suffix[1]', array_column($diff['policy']['removed'], 'field'));
        self::assertSame(['implements'], array_column($diff['policy']['added'], 'value'));
        self::assertSame([], $diff['membership']['added']);
        self::assertSame([], $diff['exposes']['removed']);
    }

    #[Test]
    public function itSeparatesExpansionFromDeclaredPolicy(): void
    {
        $architecture = ['layers' => [['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exposes' => ['App\{m}\Api']]]];
        $before = $this->load('<?php namespace App\Sales; class Api {}', $architecture);
        $after = $this->load('<?php namespace App\Billing; class Api {}', $architecture);
        $diff = SnapshotDiff::compare($before, $after, 100);
        self::assertFalse($diff['configurationChanged']);
        self::assertSame([], $diff['policy']['added']);
        self::assertSame([], $diff['policy']['removed']);
        self::assertContains('module-Sales', array_column($diff['expansion']['removed'], 'layer'));
        self::assertContains('App\Billing\Api', array_column($diff['expansion']['added'], 'value'));
        self::assertSame(['App\Billing\Api'], array_column($diff['exposes']['added'], 'name'));
        $this->assertBounded($before, $after);
    }

    #[Test]
    public function itComparesBindingsLeftToEarlierLayers(): void
    {
        $architecture = static fn(string $shared): array => ['layers' => [
            ['name' => 'shared', 'patterns' => [$shared]],
            ['name' => '{m}-rest', 'patterns' => ['App\{m}\**']],
        ]];
        $source = '<?php namespace App\Sales; class Api {}';
        $before = $this->load($source, $architecture('App\Shared'));
        $after = $this->load($source, $architecture('App\Sales'));
        $added = SnapshotDiff::compare($before, $after, 100)['expansion']['added'];
        self::assertContains(['view' => 'default', 'layer' => null, 'field' => 'absorbedBindings[0].name', 'value' => 'Sales-rest'], $added);
        self::assertContains(['view' => 'default', 'layer' => null, 'field' => 'absorbedBindings[0].takenBy[0]', 'value' => 'shared'], $added);
    }

    private function assertBounded(DiffOperand $before, DiffOperand $after): void
    {
        $full = SnapshotDiff::compare($before, $after, 100);
        $small = SnapshotDiff::compare($before, $after, 1);
        foreach (self::SECTIONS as $section) {
            foreach (['added', 'removed'] as $side) {
                self::assertSame(\array_slice($full[$section][$side], 0, 1), $small[$section][$side]);
                self::assertSame(max(0, \count($full[$section][$side]) - 1), $small[$section]['omitted'][$side]);
            }
        }
    }

    /** @param array<string, mixed> $architecture */
    private function load(string $source, array $architecture = [], string $path = '/src'): DiffOperand
    {
        file_put_contents($this->root . '/src/A.php', $source);
        // The configuration fingerprint includes its source locator.
        $config = $this->root . '/qmx.yaml';
        file_put_contents($config, Yaml::dump(['only_rules' => ['architecture.layer-violation'], 'architecture' => $architecture], 10, 2));
        $fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . $path)],
            [],
            static function (ContainerBuilder $container): void {
                $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
            },
            function (ContainerBuilder $container, ArrayInput $input): void {
                $capture = $container->get(SnapshotAnalysis::class);
                self::assertInstanceOf(SnapshotAnalysis::class, $capture);
                $invocation = $capture->open($input, $this->limits);
                self::assertNotNull($invocation);
                $this->invocation = $invocation;
            },
            ['--config' => $config],
        );
        $run = $fixture->prepared()->runConfiguration;
        $files = new ProjectFiles($run->projectRoot, AbsolutePath::fromString($this->root . '-cache'));
        $build = hash('sha256', 'diff');
        $assignments = new AssignmentStream();
        $recording = new Recording($files, $build, $assignments, $this->limits);
        try {
            $pair = $this->invocation->analyze($run, MetricRequirement::Required, $recording);
            self::assertIsArray($pair);
            self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
            $live = $pair[1];
            $this->invocation->deliver($recording, static function (): void {});
            unset($pair);
            $id = $recording->publish($live, null, static function (): void {})->summary['id'];
        } finally {
            $recording->discard();
            $fixture->close();
        }

        return DiffOperand::from((new ObservationReader($this->limits, $build, $assignments))->fixed($files, $id));
    }
}
