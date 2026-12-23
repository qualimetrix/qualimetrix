<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(LayerViolationRule::class)]
#[CoversClass(InternalAccessRule::class)]
#[CoversClass(CheckCommand::class)]
final class DeclaredBoundariesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const string CHANNEL = 'architecture.layer-violation';

    /** @return iterable<string, array{string, list<array{string, string, string, string, string, int}>}> */
    public static function boundaries(): iterable
    {
        $tariff = [self::CHANNEL, 'default', 'App\Billing\TariffPolicy', 'class:App\Orders\SurchargeRule', 'property_type', 9];
        yield 'C1a mutual subjects without a class cycle' => ['C1a', [$tariff]];
        yield 'C1c triangle' => ['C1c', [
            [self::CHANNEL, 'default', 'App\Shipping\Fee', 'class:App\Billing\Amount', 'property_type', 29],
        ]];
        yield 'C1d two cycles sharing orders' => ['C1d', [
            $tariff,
            [self::CHANNEL, 'default', 'App\Shipping\Fee', 'class:App\Orders\SurchargeRule', 'property_type', 34],
        ]];
        yield 'C1e unassigned bridge' => ['C1e', []];
        yield 'C2a independent role and subject views' => ['C2a', [
            [self::CHANNEL, 'roles', 'App\Commerce\Billing\Domain\Amount', 'class:App\Commerce\Orders\Api\Checkout', 'property_type', 9],
            [self::CHANNEL, 'subjects', 'App\Commerce\Billing\Domain\Amount', 'class:App\Commerce\Orders\Api\Checkout', 'property_type', 9],
        ]];
        yield 'C5a only the contract is exposed' => ['C5a', [
            ['architecture.internal-access', 'default', 'App\Orders\Checkout', 'class:App\Billing\Internal\Calculator', 'property_type', 10],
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
        if ($case === 'C5a') {
            self::assertEqualsCanonicalizing([
                'App\Billing\Contract\AmountQuery',
                'App\Billing\Internal\Calculator',
            ], array_column($run->graph(self::ROOT . $case, 'qmx.yaml')['edges'], 'target'));
        }
        if ($expected === []) {
            $edges = $run->graph(self::ROOT . $case, 'qmx.yaml')['edges'];
            self::assertCount($case === 'C1e' ? 3 : 2, $edges);
        }
        foreach ($outcome->diagnostics as $index => $row) {
            $advice = $row['recommendation'];
            if (!\in_array($case, ['C1a', 'C1c', 'C1d'], true)) {
                self::assertStringNotContainsString('Observed cycle', $advice);
                self::assertStringNotContainsString('Allowed cycle', $advice);
                continue;
            }

            self::assertStringContainsString('Observed cycle', $advice);
            self::assertStringContainsString('Return path:', $advice);
            $return = explode('Return path:', $advice, 2)[1];
            $hops = match (true) {
                $case === 'C1c' => [
                    ['billing', 'orders', 'App\Billing\Rate', 'App\Orders\Cart', 11],
                    ['orders', 'shipping', 'App\Orders\Checkout', 'App\Shipping\Parcel', 20],
                ],
                $outcome->findings[$index][5] === 34 => [
                    ['orders', 'shipping', 'App\Orders\Delivery', 'App\Shipping\Parcel', 25],
                ],
                default => [['orders', 'billing', 'App\Orders\Checkout', 'App\Billing\Amount', 18]],
            };
            self::assertSame(\count($hops), substr_count($return, '1 class pair'));
            foreach ($hops as [$from, $to, $source, $target, $line]) {
                foreach ([$from, $to, ' → ', $source, $target, 'Edges.php:' . $line] as $part) {
                    self::assertStringContainsString($part, $return);
                }
            }
        }
    }

    #[Test]
    public function itReportsTheUnassignedC1eBridgeAsACoverageGap(): void
    {
        $result = (new ControlCaseRun())->run(self::ROOT . 'C1e', 'coverage.yaml');
        self::assertSame(2, $result->exitCode, $result->stderr);
        self::assertSame([
            ['architecture.coverage-gap', 'default', '(project)', null, null, null],
        ], $result->findings);
        self::assertStringContainsString('App\Bridge\Link', $result->diagnostics[0]['recommendation']);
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
            $tuple = [self::CHANNEL, 'default', 'App\Billing\Amount', 'class:App\\Orders\\' . $target, $kind, $line];
            $index = array_search($tuple, $outcome->findings, true);
            self::assertIsInt($index, $kind);
            self::assertStringContainsString(', ' . $description . ')', $outcome->diagnostics[$index]['message']);
        }
    }
}
