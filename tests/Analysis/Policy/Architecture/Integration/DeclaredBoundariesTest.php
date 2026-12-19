<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(LayerViolationRule::class)]
#[CoversClass(CheckCommand::class)]
final class DeclaredBoundariesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const string CHANNEL = 'architecture.layer-violation';

    /** @return iterable<string, array{string, list<array{string, string, string, string, string, int}>}> */
    public static function boundaries(): iterable
    {
        $tariff = [self::CHANNEL, '', 'App\Billing\TariffPolicy', 'class:App\Orders\SurchargeRule', 'property_type', 9];
        yield 'C1a mutual subjects without a class cycle' => ['C1a', [$tariff]];
        yield 'C1c triangle' => ['C1c', [
            [self::CHANNEL, '', 'App\Shipping\Fee', 'class:App\Billing\Amount', 'property_type', 29],
        ]];
        yield 'C1d two cycles sharing orders' => ['C1d', [
            $tariff,
            [self::CHANNEL, '', 'App\Shipping\Fee', 'class:App\Orders\SurchargeRule', 'property_type', 34],
        ]];
        yield 'C1e unassigned bridge' => ['C1e', []];
        yield 'C1f cross-instance glob' => ['C1f', []];
        yield 'C2a role and subject cross product' => ['C2a', [
            [self::CHANNEL, '', 'App\Commerce\Billing\Domain\Amount', 'class:App\Commerce\Orders\Api\Checkout', 'property_type', 9],
        ]];
        yield 'C5a contract before implementation' => ['C5a', [
            [self::CHANNEL, '', 'App\Orders\Checkout', 'class:App\Billing\Internal\Calculator', 'property_type', 10],
        ]];
        yield 'C5b mutual ports' => ['C5b', []];
    }

    /** @param list<array{string, string, string, string, string, int}> $expected */
    #[Test]
    #[DataProvider('boundaries')]
    public function itJudgesOnlyTheForbiddenClassEdges(string $case, array $expected): void
    {
        $run = new ControlCaseRun();
        $outcome = $run->run(self::ROOT . $case, 'qmx.yaml');
        self::assertSame(0, $outcome->exitCode, $outcome->stderr);
        $actual = $outcome->findings;
        sort($actual);
        self::assertSame($expected, $actual);
        if ($expected === []) {
            $edges = $run->graph(self::ROOT . $case, 'qmx.yaml')['edges'];
            self::assertCount($case === 'C1e' ? 3 : 2, $edges);
        }
        foreach ($outcome->diagnostics as $row) {
            if ($case === 'C1d') {
                self::assertStringNotContainsStringIgnoringCase('cycle', $row['message']);
            }
            self::assertStringNotContainsStringIgnoringCase('cycle', $row['recommendation']);
        }
    }

    #[Test]
    public function itReportsC5cRelationTokensAndTheirHumanDescriptions(): void
    {
        $outcome = (new ControlCaseRun())->run(self::ROOT . 'C5c', 'qmx.yaml');
        self::assertSame(0, $outcome->exitCode, $outcome->stderr);
        $relations = [
            'extends' => ['Base', 8, 'extends class'],
            'implements' => ['Port', 8, 'implements interface'],
            'attribute' => ['Marker', 7, 'uses attribute'],
            'attribute_argument' => ['Cart', 7, 'uses in attribute argument'],
            'property_type' => ['Cart', 10, 'uses as property type'],
            'type_hint' => ['Cart', 12, 'uses as type hint'],
        ];
        self::assertCount(\count($relations), $outcome->findings);
        foreach ($relations as $kind => [$target, $line, $description]) {
            $tuple = [self::CHANNEL, '', 'App\Billing\Amount', 'class:App\\Orders\\' . $target, $kind, $line];
            $index = array_search($tuple, $outcome->findings, true);
            self::assertIsInt($index, $kind);
            self::assertStringContainsString(', ' . $description . ')', $outcome->diagnostics[$index]['message']);
        }
    }
}
