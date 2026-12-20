<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\GraphExport\GraphExportCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(GraphExportCommand::class)]
final class ConsumerGraphTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../Analysis/Policy/Architecture/Fixtures/ControlCases/';

    #[Test]
    public function itExportsBothC4aConsumersAndTheReadersOwnDependency(): void
    {
        $graph = (new ControlCaseRun())->graph(self::ROOT . 'C4a', 'qmx.yaml');
        self::assertSame([
            ['App\Commerce\FilterExpressionReader', 'App\Commerce\FilterToken', ['new', 'type_hint'], 2],
            ['App\Commerce\ListFiltersController', 'App\Commerce\FilterExpressionReader', ['type_hint'], 1],
            ['App\Commerce\ListProductsController', 'App\Commerce\FilterExpressionReader', ['type_hint'], 1],
        ], self::edges($graph));
    }

    #[Test]
    public function itAggregatesTheThreeC4bRoutesAndBothDtosAtControllerLevel(): void
    {
        $graph = (new ControlCaseRun())->graph(self::ROOT . 'C4b', 'qmx.yaml');
        self::assertSame([
            ['App\Commerce\ProductsController', 'App\Commerce\Route', ['attribute'], 3],
            ['App\Commerce\ProductsController', 'App\Commerce\SearchRequest', ['type_hint'], 1],
            ['App\Commerce\ProductsController', 'App\Commerce\SearchResult', ['new', 'type_hint'], 2],
        ], self::edges($graph));
    }

    #[Test]
    public function itOnlySeesTheC4cPreviewConsumerWhenTestsAreInScope(): void
    {
        $case = self::ROOT . 'C4c';
        $source = (new ControlCaseRun())->graph($case, 'qmx.yaml');
        self::assertSame(['App\Commerce\PreviewFilter', 'App\Commerce\UnusedFilter'], array_column($source['nodes'], 'fqn'));
        self::assertSame([], $source['edges']);

        $all = (new ControlCaseRun(path: '.'))->graph($case, 'qmx.yaml');
        self::assertContains('App\Commerce\UnusedFilter', array_column($all['nodes'], 'fqn'));
        self::assertSame([
            ['App\Tests\PreviewFilterTest', 'App\Commerce\PreviewFilter', ['new'], 1],
            ['App\Tests\PreviewFilterTest', 'PHPUnit\Framework\Attributes\Test', ['attribute'], 1],
            ['App\Tests\PreviewFilterTest', 'PHPUnit\Framework\TestCase', ['extends'], 1],
        ], self::edges($all));
    }

    /**
     * @param array<string, mixed> $graph
     *
     * @return list<array{string, string, list<string>, int}>
     */
    private static function edges(array $graph): array
    {
        $edges = [];
        foreach ($graph['edges'] as $edge) {
            $edges[] = [$edge['from'], $edge['to'], $edge['types'], $edge['count']];
        }

        return $edges;
    }
}
