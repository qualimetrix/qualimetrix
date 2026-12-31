<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Collection\CollectionObservation;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Measurement\RunMeasurement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationStoreInterface;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(CollectionObservation::class)]
final class CollectionObservationTest extends TestCase
{
    #[Test]
    public function itFoldsWorkerMatchesWithAndWithoutOrderedObservations(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }
        $parent = getmypid();
        self::assertIsInt($parent);
        $directory = sys_get_temp_dir() . '/qmx-observed-workers-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $root = AbsolutePath::fromString($directory)->canonicalize();
        $files = $versions = [];
        try {
            foreach (range(99, 0) as $index) {
                $name = $index . '.php';
                $content = "<?php class Example{$index} {}";
                $path = $root->value() . '/' . $name;
                file_put_contents($path, $content);
                $files[] = new SplFileInfo('./' . $name);
                $versions[$name] = new ChildSourceVersion($parent, hash('sha256', $content));
            }
            $fixture = PreparedAnalysis::start($root, [$root], [], static function (ContainerBuilder $container): void {
                $container->getAlias(CollectionOrchestratorInterface::class)->setPublic(true);
                $container->getAlias(ParallelConfigurationStoreInterface::class)->setPublic(true);
                $container->getDefinition(RunMeasurement::class)->setPublic(true);
            });
            $container = $fixture->container();
            $parallel = $container->get(ParallelConfigurationStoreInterface::class);
            $orchestrator = $container->get(CollectionOrchestratorInterface::class);
            $measurement = $container->get(RunMeasurement::class);
            self::assertInstanceOf(ParallelConfigurationStoreInterface::class, $parallel);
            self::assertInstanceOf(CollectionOrchestratorInterface::class, $orchestrator);
            self::assertInstanceOf(RunMeasurement::class, $measurement);
            $parallel->replace(new ParallelConfiguration(2));
            foreach ([true, false] as $observe) {
                $result = $orchestrator->collect(
                    $files,
                    $measurement->startRepository(),
                    $root,
                    sourceVersions: $versions,
                    shouldObserveSources: $observe,
                    requestedSources: ['./3.php' => true],
                );
                self::assertSame(['./3.php'], array_keys($result->requestedObservations));
                $requested = $result->requestedObservations['./3.php'];
                self::assertSame(96, $requested->slot->ordinal);
                self::assertSame(hash('sha256', '<?php class Example3 {}'), $requested->proof?->sha256);
                self::assertSame(100, $result->filesAnalyzed);
                self::assertSame([], $result->failures);
                self::assertSame(array_keys($versions), array_keys($result->versionMatches));
                if (!$observe) {
                    self::assertNull($result->observations);
                    continue;
                }
                self::assertNotNull($result->observations);
                self::assertCount(100, $result->observations);
                self::assertSame($requested, $result->observations[96]);
                foreach ($result->observations as $ordinal => $row) {
                    self::assertSame($ordinal, $row->slot->ordinal);
                    self::assertSame($root->value() . '/' . $files[$ordinal]->getFilename(), $row->slot->lexicalPath->value());
                    self::assertSame($versions[$files[$ordinal]->getFilename()]->key(), $row->proof?->sha256);
                }
            }
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            foreach ($files as $file) {
                unlink($root->value() . '/' . $file->getFilename());
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itKeepsTheOriginalRosterAndGitMatchesAcrossCollectionModes(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-observation-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $root = AbsolutePath::fromString((string) realpath($directory));
        $valid = "\xef\xbb\xbf<?php\r\n// unique-source-body\r\nclass Example {}\r\n";
        $invalid = "<?php function (";
        file_put_contents($directory . '/Z.php', $valid);
        file_put_contents($directory . '/A.php', $invalid);
        try {
            $fixture = PreparedAnalysis::start($root, [$root], [], static function (ContainerBuilder $container): void {
                $container->getAlias(CollectionOrchestratorInterface::class)->setPublic(true);
                $container->getDefinition(RunMeasurement::class)->setPublic(true);
            });
            $orchestrator = $fixture->container()->get(CollectionOrchestratorInterface::class);
            $measurement = $fixture->container()->get(RunMeasurement::class);
            self::assertInstanceOf(CollectionOrchestratorInterface::class, $orchestrator);
            self::assertInstanceOf(RunMeasurement::class, $measurement);
            $files = array_map(static fn(string $name): SplFileInfo => new SplFileInfo('./' . $name), ['Z.php', 'Missing.php', 'A.php']);
            $version = self::createStub(SourceVersionInterface::class);
            $version->method('key')->willReturn('git-version');
            $version->method('matches')->willReturnCallback(static fn(string $bytes): bool => $bytes === $valid);
            foreach (CollectionMode::cases() as $mode) {
                $versions = ['Z.php' => $version];
                $result = $orchestrator->collect($files, $measurement->startRepository(), $root, $mode, $versions, shouldObserveSources: true);
                $plain = $orchestrator->collect($files, $measurement->startRepository(), $root, $mode, $versions);
                self::assertSame([], $plain->requestedObservations);
                $sparse = $orchestrator->collect(
                    $files,
                    $measurement->startRepository(),
                    $root,
                    $mode,
                    requestedSources: ['./Z.php' => true, './A.php' => true],
                );
                self::assertNull($sparse->observations);
                self::assertSame(['./Z.php', './A.php'], array_keys($sparse->requestedObservations));
                self::assertSame(hash('sha256', $valid), $sparse->requestedObservations['./Z.php']->proof?->sha256);
                self::assertSame(2, $sparse->requestedObservations['./A.php']->slot->ordinal);
                self::assertSame(FileProcessingFailureKind::Parse, $sparse->requestedObservations['./A.php']->failure);
                self::assertSame(1, $result->filesAnalyzed);
                self::assertSame(2, $result->filesSkipped);
                self::assertNull($result->failures[1]->observation);
                self::assertSame('git-version', $result->versionMatches['Z.php']->key);
                self::assertEquals($plain->versionMatches, $result->versionMatches);
                self::assertEquals($plain->classLikeDeclarations, $result->classLikeDeclarations);
                self::assertEquals($plain->dependencies, $result->dependencies);
                self::assertNull($plain->observations);
                self::assertNull($plain->failures[1]->observation);
                $rows = $result->observations;
                self::assertNotNull($rows);
                self::assertCount(3, $rows);
                self::assertNull($rows[0]->failure);
                self::assertSame(hash('sha256', $valid), $rows[0]->proof?->sha256);
                self::assertSame(FileProcessingFailureKind::UnreadableFile, $rows[1]->failure);
                self::assertNull($rows[1]->slot->binding);
                self::assertNull($rows[1]->proof);
                self::assertSame(FileProcessingFailureKind::Parse, $rows[2]->failure);
                self::assertSame(hash('sha256', $invalid), $rows[2]->proof?->sha256);
                self::assertStringNotContainsString('unique-source-body', serialize($rows));
            }
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            unlink($directory . '/Z.php');
            unlink($directory . '/A.php');
            rmdir($directory);
        }
    }
}
