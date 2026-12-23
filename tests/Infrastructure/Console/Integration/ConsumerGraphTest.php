<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotExportCommand::class)]
final class ConsumerGraphTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../Analysis/Policy/Architecture/Fixtures/ControlCases/';
    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/consumer-graph-' . bin2hex(random_bytes(12));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cache);
    }

    #[Test]
    public function itExportsBothC4aConsumersAndTheReadersOwnDependency(): void
    {
        $graph = $this->graph('C4a', '--path=src');
        self::assertSame([
            ['App\Commerce\ListProductsController', 'App\Commerce\FilterExpressionReader', 'type_hint', 9],
            ['App\Commerce\ListFiltersController', 'App\Commerce\FilterExpressionReader', 'type_hint', 14],
            ['App\Commerce\FilterExpressionReader', 'App\Commerce\FilterToken', 'type_hint', 19],
            ['App\Commerce\FilterExpressionReader', 'App\Commerce\FilterToken', 'new', 21],
        ], self::edges($graph, 'src/Filters.php'));
    }

    #[Test]
    public function itPreservesTheThreeC4bRoutesAndBothDtosAtControllerLevel(): void
    {
        $graph = $this->graph('C4b', '--path=src');
        self::assertSame([
            ['App\Commerce\ProductsController', 'App\Commerce\Route', 'attribute', 11],
            ['App\Commerce\ProductsController', 'App\Commerce\Route', 'attribute', 14],
            ['App\Commerce\ProductsController', 'App\Commerce\SearchRequest', 'type_hint', 15],
            ['App\Commerce\ProductsController', 'App\Commerce\SearchResult', 'type_hint', 15],
            ['App\Commerce\ProductsController', 'App\Commerce\SearchResult', 'new', 17],
            ['App\Commerce\ProductsController', 'App\Commerce\Route', 'attribute', 20],
            ['App\Commerce\Route', 'Attribute', 'attribute', 28],
            ['App\Commerce\Route', 'Attribute', 'attribute_argument', 28],
        ], self::edges($graph, 'src/Products.php'));
    }

    #[Test]
    public function itOnlySeesTheC4cPreviewConsumerWhenTestsAreInScope(): void
    {
        $source = $this->graph('C4c', '--path=src');
        self::assertSame(['App\Commerce\UnusedFilter', 'App\Commerce\PreviewFilter'], array_column($source['nodes'], 'name'));
        self::assertSame([], $source['edges']);

        $all = $this->graph('C4c', '--path=src', '--path=tests');
        self::assertNotSame($source['scope'], $all['scope']);
        self::assertContains('App\Commerce\UnusedFilter', array_column($all['nodes'], 'name'));
        self::assertSame([
            ['App\Tests\PreviewFilterTest', 'PHPUnit\Framework\TestCase', 'extends', 11],
            ['App\Tests\PreviewFilterTest', 'PHPUnit\Framework\Attributes\Test', 'attribute', 13],
            ['App\Tests\PreviewFilterTest', 'App\Commerce\PreviewFilter', 'new', 16],
        ], self::edges($all, 'tests/Preview.php'));
    }

    /** @return array<string,mixed> */
    private function graph(string $case, string ...$paths): array
    {
        $run = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:export', '--format=json',
            '--config=qmx.yaml', '--cache-dir=' . $this->cache, '--no-cache', '--workers=0', ...array_values($paths),
        ], self::ROOT . $case);
        self::assertSame(0, $run['exitCode'], $run['stderr'] . $run['stdout']);
        $graph = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($graph['complete']);

        return $graph;
    }

    /**
     * @param array<string, mixed> $graph
     *
     * @return list<array{string, string, string, int}>
     */
    private static function edges(array $graph, string $file): array
    {
        $edges = [];
        foreach ($graph['edges'] as $edge) {
            self::assertCount(1, $edge['sites']);
            $site = $edge['sites'][0];
            self::assertSame($file, $site['file']);
            $edges[] = [$edge['source'], $edge['target'], $site['kind'], $site['line']];
        }

        return $edges;
    }
}
