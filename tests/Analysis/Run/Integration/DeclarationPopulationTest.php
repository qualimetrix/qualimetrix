<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(RunPreparation::class)]
final class DeclarationPopulationTest extends TestCase
{
    #[Test]
    public function itDoesNotRetainMethodBodyFactsInArchitectureClassBags(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-body-facts-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $root = AbsolutePath::fromString($directory);
        $file = new SplFileInfo($directory . '/Service.php');
        $source = <<<'PHP'
            <?php
            namespace App;
            class Service {
                private int $value = 0;
                private function update(): void {}
                /** @qmx-threshold complexity.ccn warning=5 error=9 */
                public function process(): void {
                    // @qmx-ignore-next-line architecture.layer-violation -- fixture
                    new \Other\Example();
                    %s
                }
            }
            PHP;
        file_put_contents($file->getPathname(), \sprintf($source, ''));
        try {
            $fixture = PreparedAnalysis::start($root, [$root], ['only_rules' => ['architecture.*']], static function (ContainerBuilder $container): void {
                $container->getAlias(FileProcessorInterface::class)->setPublic(true);
            });
            $processor = $fixture->container()->get(FileProcessorInterface::class);
            self::assertInstanceOf(FileProcessorInterface::class, $processor);
            $processor->setProjectRoot($root);
            $full = $processor->process($file);
            $processor->setProjectRoot($root, CollectionMode::Declarations);
            $compact = $processor->process($file);
            self::assertCount(1, $compact->classMetrics());
            self::assertCount(1, $compact->thresholdOverrides());
            self::assertCount(1, $compact->suppressions());
            self::assertEquals($full->thresholdOverrides(), $compact->thresholdOverrides());
            self::assertEquals($full->suppressions(), $compact->suppressions());
            file_put_contents($file->getPathname(), \sprintf($source, '++$this->value; $this->update();'));
            $changed = $processor->process($file);
            self::assertEquals($compact->classMetrics(), $changed->classMetrics());
            self::assertSame([], $changed->callableMetrics());
            $processor->setProjectRoot($root);
            self::assertNotEquals($full->classMetrics(), $processor->process($file)->classMetrics());
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            unlink($file->getPathname());
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function populations(): iterable
    {
        yield 'layer policies' => ['Policy/Architecture/Fixtures'];
        yield 'cycles' => ['Evidence/CircularDependency/Fixtures'];
    }

    /** @return iterable<string, array{string}> */
    public static function selections(): iterable
    {
        foreach ([...ArchitectureChannels::GRAPH_ONLY_PRODUCERS, ...CircularDependencyPreparationInterface::GRAPH_ONLY_PRODUCERS, 'architecture.*'] as $name) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[DataProvider('selections')]
    public function itPreservesArchitectureEvidenceWithoutMeasuringBodies(string $selection): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2));
        $paths = [];
        foreach (self::populations() as [$directory]) {
            $paths[] = AbsolutePath::fromString($root->value() . '/' . $directory);
        }
        $fixture = PreparedAnalysis::start($root, $paths, [
            'include_generated' => true,
            'only_rules' => [$selection],
            'rules' => ['architecture.unassigned-class' => ['mode' => 'warn']],
            'architecture' => ['coverage-gap' => 'error', 'layers' => [
                ['name' => 'domain', 'patterns' => ['Fixtures\AncestryBorderSample\Domain\**']],
                ['name' => 'infra', 'patterns' => ['Fixtures\AncestryBorderSample\Infra\**']],
                ['name' => 'missing', 'patterns' => ['Missing\**']],
            ], 'allow' => ['domain' => [], 'infra' => [], 'missing' => []]],
        ]);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            $configuration = $fixture->prepared()->runConfiguration;
            [$full] = $preparation->prepare($configuration);
            [$reduced] = $preparation->prepare($configuration, CollectionMode::Declarations);
            [$again] = $preparation->prepare($configuration);
            $witness = match ($selection) {
                ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME => ArchitectureChannels::COVERAGE_DIAGNOSTIC_NAME,
                'architecture.*' => ArchitectureChannels::PRODUCER_RULE_NAME,
                default => $selection,
            };
            self::assertContains($witness, array_column($full->ruleExecution->produced, 'ruleName'));
            self::assertTrue($full->coverage->isComplete());
            self::assertEquals($full->ruleExecution->produced, $again->ruleExecution->produced);
            self::assertNotEmpty(iterator_to_array($again->context->metrics->allCallables()));
            self::assertEquals($full->coverage, $reduced->coverage);
            self::assertEquals($full->context->metrics->mixedSpellings(), $reduced->context->metrics->mixedSpellings());
            self::assertEquals($full->ruleExecution->produced, $reduced->ruleExecution->produced);
            self::assertEquals($full->ruleExecution->published, $reduced->ruleExecution->published);
            self::assertEquals($full->suppressions, $reduced->suppressions);
            self::assertEquals($full->thresholdOverrides, $reduced->thresholdOverrides);
            self::assertEqualsCanonicalizing($full->namespaceTree->getAllNamespaces(), $reduced->namespaceTree->getAllNamespaces());
            $before = FileNamespaceIndex::fromRepository($full->context->metrics);
            $after = FileNamespaceIndex::fromRepository($reduced->context->metrics);
            foreach ($full->coverage->analyzedFiles as $file) {
                self::assertSame($before->namespacesOf($file), $after->namespacesOf($file), $file->value());
                self::assertSame($before->lexicalNamespacesOf($file), $after->lexicalNamespacesOf($file), $file->value());
            }
            self::assertSame([], iterator_to_array($reduced->context->metrics->allCallables()));
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    #[DataProvider('populations')]
    public function itObservesTheFullMetricPopulationInGraphDeclarations(string $directory): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/' . $directory);
        $fixture = PreparedAnalysis::start($root, [$root], [
            'include_generated' => true,
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
        ]);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            [$run] = $preparation->prepare($fixture->prepared()->runConfiguration);
            self::assertTrue($run->coverage->isComplete());
            $context = $run->context;
            self::assertNotNull($context->dependencyGraph);
            $logical = $exact = [];
            foreach ($context->dependencyGraph->getClassLikeDeclarations() as $fact) {
                $logical[$fact->logical->symbolPath->toCanonical()] = true;
                $exact[] = $fact->declaration->toCanonical();
            }
            self::assertNotEmpty($logical);

            $classes = $declarations = [];
            foreach ($context->metrics->allLogicalClasses() as $info) {
                $classes[] = $info->symbolPath->toCanonical();
            }
            foreach ($context->metrics->allClassDeclarations() as $info) {
                $declarations[] = $info->subject?->declarationPath()?->toCanonical();
            }
            // Callable owners can enter the metric index before an earlier empty class.
            self::assertEqualsCanonicalizing($classes, array_keys($logical));
            self::assertEqualsCanonicalizing($declarations, $exact);
        } finally {
            $fixture->close();
        }
    }
}
