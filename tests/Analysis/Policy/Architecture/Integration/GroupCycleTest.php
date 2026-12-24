<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleRule;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessRule;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(GroupCycleRule::class)]
#[CoversClass(InternalAccessRule::class)]
#[CoversClass(CheckCommand::class)]
final class GroupCycleTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const string CYCLE = 'architecture.group-cycle';
    private const string INTERNAL = 'architecture.internal-access';
    private const string DENIED = 'architecture.layer-violation';

    #[Test]
    public function itJudgesDocumentedPairsPerViewEvenWhenClassCyclesIgnoreThem(): void
    {
        $case = \constant('QMX_TEST_PROCESS_ROOT') . '/doc-pairs-' . bin2hex(random_bytes(12));
        mkdir($case . '/src', 0o700, true);
        try {
            file_put_contents($case . '/src/Example.php', <<<'PHP'
                <?php
                namespace App\Orders;
                use App\Billing\Amount;
                final class Cart {
                    /** @return array{Amount, Amount} */
                    public function amounts(): array { return []; }
                }
                namespace App\Billing;
                final class Amount { public \App\Orders\Cart $cart; }
                namespace App\Orders;
                use App\Billing\Amount as Item;
                /**
                 * @template Item of \App\Billing\Amount
                 * @property array< $broken
                 */
                final class Templated {
                    /** @return Item */
                    public function item() {}
                }
                /** @template */
                final class Uncertain {
                    /** @return Item */
                    public function item() {}
                }
                /** @phpstan-import-type Original from Source as Item */
                final class Aliased {
                    /** @return Item */
                    public function item() {}
                }
                PHP);
            file_put_contents($case . '/qmx.yaml', <<<'YAML'
                paths: [src]
                rules:
                  architecture.circular-dependency:
                    ignore-relations: [docblock]
                architecture:
                  views:
                    explicit:
                      layers:
                        - name: orders
                          patterns: ['App\Orders']
                        - name: billing
                          patterns: ['App\Billing']
                      allow:
                        orders:
                          - target: 'bill*'
                            relations: [docblock]
                        billing: ['ord*']
                    native:
                      layers:
                        - name: orders
                          patterns: ['App\Orders']
                        - name: billing
                          patterns: ['App\Billing']
                      allow:
                        orders:
                          - target: 'bill*'
                            relations: [type_reference]
                        billing: ['ord*']
                    private:
                      layers:
                        - name: orders
                          patterns: ['App\Orders']
                        - name: billing
                          patterns: ['App\Billing']
                          exposes: []
                      allow:
                        orders: ['bill*']
                        billing: ['ord*']
                YAML);
            $result = (new ControlCaseRun())->run($case, 'qmx.yaml');
            $doc = ['App\Orders\Cart', 'class:App\Billing\Amount', 'docblock', 5];
            $back = ['App\Billing\Amount', 'class:App\Orders\Cart', 'property_type', 9];
            self::assertEqualsCanonicalizing([
                [self::CYCLE, 'explicit', ...$doc],
                [self::CYCLE, 'explicit', ...$doc],
                [self::CYCLE, 'explicit', ...$back],
                [self::DENIED, 'native', ...$doc],
                [self::DENIED, 'native', ...$doc],
                [self::INTERNAL, 'private', ...$doc],
                [self::INTERNAL, 'private', ...$doc],
                [self::CYCLE, 'private', ...$back],
            ], $result->findings, $result->stderr);
            foreach ($result->diagnostics as $row) {
                self::assertStringContainsString($row['view'] === 'native' ? 'Observed cycle' : 'Allowed cycle', $row['recommendation']);
                self::assertStringContainsString('1 class pair', $row['recommendation']);
            }
        } finally {
            unlink($case . '/src/Example.php');
            unlink($case . '/qmx.yaml');
            rmdir($case . '/src');
            rmdir($case);
        }
    }

    #[Test]
    public function itTakesOnlyTheSitesAMarkedPermissionAdmitsOutOfTheCycle(): void
    {
        $case = \constant('QMX_TEST_PROCESS_ROOT') . '/marked-return-' . bin2hex(random_bytes(12));
        mkdir($case . '/src', 0o700, true);
        file_put_contents($case . '/src/Example.php', <<<'PHP'
            <?php
            namespace App\Catalog;
            use App\Billing\Invoice;
            final class Item {
                public Invoice $before;
                public function issue(): void { new Invoice(); }
                public Invoice $after;
            }
            namespace App\Billing;
            final class Invoice { public \App\Catalog\Item $item; }
            PHP);
        $layers = "      layers:\n        - {name: catalog, patterns: ['App\\Catalog']}\n        - {name: billing, patterns: ['App\\Billing']%s}\n      allow:\n";
        $narrow = "        catalog: [{target: billing, relations: [type_reference], allow_cycle: true}]\n        'cat*': ['bil*']\n";
        file_put_contents($case . '/qmx.yaml', "paths: [src]\narchitecture:\n  views:\n"
            . "    whole:\n" . \sprintf($layers, '') . "        catalog: [{target: billing, allow_cycle: true}]\n        'cat*': ['bil*']\n        billing: [catalog]\n"
            . "    narrow:\n" . \sprintf($layers, '') . $narrow . "        billing: ['cat*']\n"
            . "    private:\n" . \sprintf($layers, ', exposes: []') . $narrow . "        billing: ['cat*']\n"
            . "    denied:\n" . \sprintf($layers, '') . $narrow . "        billing: [{target: 'cat*', relations: [extends]}]\n"
            . "    settled:\n" . \sprintf($layers, '') . "        catalog: [{target: billing, allow_cycle: true}]\n        billing: [{target: catalog, relations: [extends]}]\n");

        $result = (new ControlCaseRun(rules: [self::INTERNAL, self::CYCLE, self::DENIED]))->run($case, 'qmx.yaml');

        $out = ['App\Catalog\Item', 'class:App\Billing\Invoice'];
        $back = ['App\Billing\Invoice', 'class:App\Catalog\Item', 'property_type', 10];
        self::assertEqualsCanonicalizing([
            [self::CYCLE, 'narrow', ...$out, 'new', 6],
            [self::CYCLE, 'narrow', ...$back],
            [self::INTERNAL, 'private', ...$out, 'property_type', 5],
            [self::INTERNAL, 'private', ...$out, 'new', 6],
            [self::INTERNAL, 'private', ...$out, 'property_type', 7],
            [self::CYCLE, 'private', ...$back],
            [self::DENIED, 'denied', ...$back],
            [self::DENIED, 'settled', ...$back],
        ], $result->findings, $result->stderr);
        foreach ($result->diagnostics as $row) {
            if ($row['view'] === 'denied') {
                self::assertStringContainsString('(new, src/Example.php:6)', $row['recommendation']);
            }
            $cycle = match ($row['view']) {
                'narrow' => 'Allowed cycle',
                'private' => $row['edge']['type'] === 'new' || $row['line'] === 10 ? 'Allowed cycle' : null,
                'denied' => 'Observed cycle',
                default => null,
            };
            if ($cycle === null) {
                self::assertStringNotContainsString('cycle', $row['recommendation']);
            } else {
                self::assertStringContainsString($cycle, $row['recommendation']);
            }
        }
    }

    /** @return iterable<string, array{string, list<array{string, string, int}>, list<string>}> */
    public static function components(): iterable
    {
        $mutual = [
            ['App\Billing\TariffPolicy', 'class:App\Orders\SurchargeRule', 9],
            ['App\Orders\Checkout', 'class:App\Billing\Amount', 18],
        ];
        $members = ['subject-Billing', 'subject-Orders', 'subject-Shipping'];
        yield 'C1c triangle' => ['C1c', [
            ['App\Billing\Rate', 'class:App\Orders\Cart', 11],
            ['App\Orders\Checkout', 'class:App\Shipping\Parcel', 20],
            ['App\Shipping\Fee', 'class:App\Billing\Amount', 29],
        ], $members];
        yield 'C1d two cycles sharing orders' => ['C1d', [
            ...$mutual,
            ['App\Orders\Delivery', 'class:App\Shipping\Parcel', 25],
            ['App\Shipping\Fee', 'class:App\Orders\SurchargeRule', 34],
        ], $members];
        yield 'C1f cross-instance glob' => ['C1f', $mutual, ['subject-Billing', 'subject-Orders']];
    }

    /**
     * @param list<array{string, string, int}> $edges
     * @param list<string> $members
     */
    #[Test]
    #[DataProvider('components')]
    public function itReportsEverySiteAndOneComponentInText(string $case, array $edges, array $members): void
    {
        $run = new ControlCaseRun();
        $config = '../C1f/qmx.yaml';
        $result = $run->run(self::ROOT . $case, $config);
        self::assertSame(0, $result->exitCode, $result->stderr);
        $expected = [];
        foreach ($edges as [$source, $target, $line]) {
            $expected[] = [self::CYCLE, 'default', $source, $target, 'property_type', $line];
        }
        self::assertEqualsCanonicalizing($expected, $result->findings);
        foreach ($result->diagnostics as $row) {
            self::assertSame('warning', $row['severity']);
            foreach (['Allowed cycle', '1 class pair', 'allow_cycle: true', ...$members] as $part) {
                self::assertStringContainsString($part, $row['recommendation']);
            }
        }
        $text = $run->text(self::ROOT . $case, $config);
        self::assertSame(1, substr_count($text, 'Allowed cycle'));
        self::assertSame(\count($edges), substr_count($text, 'warning[architecture.group-cycle]'));
    }

    #[Test]
    public function itJudgesC5bMutualPortsOnlyInTheAcyclicView(): void
    {
        $result = (new ControlCaseRun())->run(self::ROOT . 'C5b', 'glob.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertEqualsCanonicalizing([
            [self::CYCLE, 'contexts', 'App\Orders\Checkout', 'class:App\Billing\Contract\AmountQuery', 'property_type', 9],
            [self::CYCLE, 'contexts', 'App\Billing\Calculator', 'class:App\Orders\Contract\CartQuery', 'property_type', 20],
        ], $result->findings);
    }

    #[Test]
    public function itUsesCapturedBindingsAndRelationsAndCountsDuplicateTargetsOnlyForLegacyViolations(): void
    {
        $result = (new ControlCaseRun())->run(self::ROOT . 'Captured', 'qmx.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        $cart = ['App\Shop\Billing\Rate', 'class:App\Shop\Orders\Cart', 'property_type', 9];
        $outside = ['App\Shop\Billing\Rate', 'class:App\Other\Orders\Cart', 'property_type', 10];
        self::assertEqualsCanonicalizing([
            [self::CYCLE, 'matched', ...$cart],
            [self::CYCLE, 'matched', 'App\Shop\Orders\Checkout', 'class:App\Shop\Billing\Amount', 'property_type', 21],
            [self::DENIED, 'matched', ...$outside],
            [self::DENIED, 'filtered', ...$outside],
            [self::DENIED, 'filtered', ...$cart],
            [self::DENIED, 'filtered', ...$cart],
        ], $result->findings);
        $parallel = (new ControlCaseRun(workers: 2))->run(self::ROOT . 'Captured', 'qmx.yaml');
        self::assertSame($result->exitCode, $parallel->exitCode, $parallel->stderr);
        self::assertSame($result->findings, $parallel->findings);
        self::assertSame(array_column($result->diagnostics, 'recommendation'), array_column($parallel->diagnostics, 'recommendation'));
        foreach ($result->diagnostics as $row) {
            if ($row['line'] === 10) {
                self::assertStringNotContainsString('Observed cycle', $row['recommendation']);
            } elseif ($row['view'] === 'filtered') {
                self::assertStringContainsString('Observed cycle', $row['recommendation']);
                self::assertStringContainsString('App\Shop\Orders\Checkout', $row['recommendation']);
            } else {
                self::assertStringContainsString('1 class pair', $row['recommendation']);
            }
        }
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function selections(): iterable
    {
        yield 'both' => [[self::INTERNAL, self::CYCLE]];
        yield 'internal only' => [[self::INTERNAL]];
        yield 'cycle only' => [[self::CYCLE]];
        yield 'neither' => [[self::DENIED]];
    }

    /** @param non-empty-list<string> $rules */
    #[Test]
    #[DataProvider('selections')]
    public function itKeepsPrivateSitesWithInternalAccessEvenWhenAcceptedOrIgnored(array $rules): void
    {
        $case = self::ROOT . 'C5b';
        $run = new ControlCaseRun(path: '.', rules: $rules);
        $internal = \in_array(self::INTERNAL, $rules, true);
        $cycle = \in_array(self::CYCLE, $rules, true);
        $checkout = ['App\Orders\Checkout', 'class:App\Billing\Contract\AmountQuery', 'property_type', 9];
        $calculator = ['App\Billing\Calculator', 'class:App\Orders\Contract\CartQuery', 'property_type'];
        $closed = $internal ? [
            [self::INTERNAL, 'mixed', ...$checkout],
            [self::INTERNAL, 'private', ...$checkout],
            [self::INTERNAL, 'private', ...$calculator, 20],
        ] : [];
        $public = $cycle ? [[self::CYCLE, 'mixed', ...$calculator, 20]] : [];

        $result = $run->run($case, 'access.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertEqualsCanonicalizing([...$closed, ...$public], $result->findings);
        foreach ($result->diagnostics as $row) {
            foreach (['Allowed cycle', '1 class pair', 'allow_cycle: true'] as $part) {
                self::assertStringContainsString($part, $row['recommendation']);
            }
        }

        $mutual = $run->run($case, 'mutual.yaml');
        self::assertEqualsCanonicalizing($closed, $mutual->findings);
        foreach ($mutual->diagnostics as $row) {
            self::assertStringNotContainsString('Allowed cycle', $row['recommendation']);
        }
        $baseline = (new ControlCaseRun(path: '.', rules: [self::INTERNAL]))->capture($case, 'mutual.yaml');
        $accepted = $run->run($case, 'access.yaml', $baseline);
        self::assertSame([], $accepted->staleEntries);
        self::assertSame($public, $accepted->findings);

        $inline = $run->run(self::ROOT . 'C5bInline', '../C5b/access.yaml');
        self::assertSame(0, $inline->exitCode, $inline->stderr);
        $remaining = $internal ? [
            [self::INTERNAL, 'private', ...$calculator, 21],
            [self::INTERNAL, 'private', ...$calculator, 23],
        ] : [];
        if ($cycle) {
            $remaining[] = [self::CYCLE, 'mixed', ...$calculator, 21];
        }
        self::assertEqualsCanonicalizing($remaining, $inline->findings);
        foreach ($inline->diagnostics as $row) {
            self::assertStringContainsString('Allowed cycle', $row['recommendation']);
            self::assertStringContainsString('1 class pair', $row['recommendation']);
        }
    }
}
