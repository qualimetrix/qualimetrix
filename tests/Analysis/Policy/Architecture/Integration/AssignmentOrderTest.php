<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ArchitecturePolicy::class)]
#[CoversClass(ViewBinding::class)]
final class AssignmentOrderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-assignment-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        mkdir($this->root . '/lib');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}}}');
        file_put_contents($this->root . '/lib/I.php', '<?php namespace Lib; interface I {}');
        file_put_contents($this->root . '/lib/Only.php', '<?php namespace Lib; class Only implements X { public function __toString(): string { return ""; } }');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    #[TestWith(['architecture.layer-declaration', true, false])]
    #[TestWith(['architecture.unmatched-type', true, false])]
    #[TestWith(['architecture.layer-violation', false, false])]
    #[TestWith(['architecture.layer-violation', false, true])]
    #[TestWith(['architecture.circular-dependency', false, false])]
    public function itReplaysThePublishedQueryBeforeResolvingAnyEndpoint(string $rule, bool $queried, bool $valid): void
    {
        // The malformed install exposes the difference between learning X before or during the walk.
        file_put_contents($this->root . '/lib/X.php', '<?php namespace Lib; ' . ($valid ? 'interface X extends I {}' : 'class X implements I {}'));
        $disabled = $rule === 'architecture.circular-dependency';
        $declarations = match (true) {
            $valid => 'class Lower {} class B {} class lower {}',
            $queried => 'class lower { function f() {} } class B {} class Lower {}',
            default => 'class lower {} class B {} class Lower {}',
        };
        file_put_contents($this->root . '/src/A.php', '<?php class A { /** @var \Lib\Only */ public $x; } ' . $declarations);
        $fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->root), [AbsolutePath::fromString($this->root . '/src')], [
            'only_rules' => [$rule],
            'rules' => $disabled ? array_fill_keys(ArchitectureChannels::HEAD_PRODUCERS, ['enabled' => false]) : [],
            'architecture' => ['layers' => [
                ['name' => 'api', 'implements' => ['Lib\I']],
                ['name' => 'other', 'extends' => ['Lib\X']],
            ]],
        ]);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            $reader = $fixture->container()->get(ExternalSupertypeSourceInterface::class);
            $policy = $fixture->container()->get(LayerPolicyPreparationInterface::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            self::assertInstanceOf(DeclaredSupertypeReader::class, $reader);
            self::assertInstanceOf(ArchitecturePolicy::class, $policy);
            foreach ([CollectionMode::Full, CollectionMode::Declarations] as $mode) {
                $attempts = $reader->declarationAttempts(100);
                $pair = $preparation->prepareObserved($fixture->prepared()->runConfiguration, $mode, new ObservedPreparation($attempts, 1000));
                self::assertNotNull($pair);
                $context = $pair[0]->context;
                $graph = $context->dependencyGraph;
                self::assertNotNull($graph);
                $classes = [];
                foreach ($graph->getClassLikeDeclarations() as $declaration) {
                    $path = $declaration->logical->symbolPath;
                    $classes[$path->toString()] = $path;
                }
                $facts = $pair[0]->observations?->assignment;
                self::assertNotNull($facts);
                self::assertTrue($policy->isCurrentBinding($facts['binding']));
                self::assertSame(!$disabled, $facts['prepared']);
                self::assertSame($queried, $facts['queried']);
                self::assertSame($disabled, $facts['paths'] === null);
                $metrics = $facts['paths'] ?? [];
                self::assertSame(['A', 'Lower', 'B'], array_keys($classes));
                $order = $valid ? ['A', 'Lower', 'B'] : ['A', 'B', 'Lower'];
                self::assertSame($disabled ? [] : $order, array_map(static fn(SymbolPath $path): string => $path->toString(), $metrics));
                $source = $attempts->referenceSource();
                $scope = $facts['queried'] ? $context->projectScope : null;
                $reference = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, $classes, $source, $scope, $metrics);
                // Isolates have no external demands that would reveal their first-use order.
                $factory = (new ReflectionProperty($reference, 'contexts'))->getValue($reference);
                self::assertInstanceOf(ClassContextFactory::class, $factory);
                $cache = (new ReflectionProperty($factory, 'contextCache'))->getValue($factory);
                self::assertIsArray($cache);
                $isolates = $disabled || $valid ? ['Lower', 'B'] : ['B', 'Lower'];
                self::assertSame(['A', 'Lib\Only', ...$isolates], array_column($cache, 'fqn'));
                $views = $policy->getPreparedConfiguration();
                self::assertSame($disabled, $views === null);
                if ($views !== null) {
                    $registry = $views->get('default')->registry();
                    self::assertTrue($reference->coversResolved($registry->contextFactory));
                    self::assertSame($valid || $queried ? 'api' : null, $registry->resolveLayer(SymbolPath::fromClassFqn('Lib\Only')));
                }
                $rows = iterator_to_array($reference->assignments(), false);
                self::assertSame(['A', 'Lower', 'B', 'Lib\Only'], array_column($rows, 'observedName'));
                self::assertSame($valid || $queried ? ['api'] : [], array_column($rows[3]->matches, 'layerName'));
                $sealed = $attempts->finish();
                self::assertNotNull($sealed);
                $demands = match (true) {
                    $queried => [true, true, 'Lib\I', true, 'Lib\X', true, 'Lib\Only'],
                    $valid => [true, 'Lib\Only', true, 'Lib\X', true, 'Lib\I'],
                    default => [true, 'Lib\Only', true, 'Lib\X'],
                };
                self::assertSame($demands, $sealed['referenceDemands']);
                $reads = match (true) {
                    $disabled => ['Lib\Only', 'Lib\X'],
                    $queried => ['Lib\Only', 'Lib\I', 'Lib\X', 'Lib\Only'],
                    default => ['Lib\Only', 'Lib\Only', 'Lib\X', 'Lib\I'],
                };
                self::assertSame($reads, array_column($sealed['events'], 'request'));
                try {
                    AssignmentBinding::forReference($policy->configuredViews())->reference($graph, $classes, $source, $scope, []);
                    self::fail('A closed declaration interval must not answer a new binding.');
                } catch (DeclarationObservationUnavailable) {
                    self::assertSame($views, $policy->getPreparedConfiguration());
                }
            }
        } finally {
            $fixture->close();
        }
    }
}
