<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(LayerViolationRule::class)]
#[CoversClass(GroupCycleRule::class)]
#[CoversClass(BaselineGenerateCommand::class)]
#[CoversClass(CheckCommand::class)]
final class AcceptedEdgesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const string CHANNEL = 'architecture.layer-violation';
    private const string CYCLE = 'architecture.group-cycle';
    private const string GLOB = '../C1f/qmx.yaml';

    #[Test]
    public function itJudgesTheNewC1bPairIndependentlyOfTheAcceptedCycle(): void
    {
        $run = new ControlCaseRun(path: '.');
        $baseline = $run->capture(self::ROOT . 'C1a', self::GLOB);
        $result = $run->run(self::ROOT . 'C1b', self::GLOB, $baseline);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $result->staleEntries);
        self::assertSame([
            [self::CYCLE, 'default', 'App\Billing\Discounts', 'class:App\Orders\Channel', 'property_type', 16],
        ], $result->findings);
        self::assertStringContainsString('2 class pairs', $result->diagnostics[0]['recommendation']);
    }

    #[Test]
    public function itDetectsTheC6gTargetSwapWithinAnAcceptedDirection(): void
    {
        $run = new ControlCaseRun(path: '.');
        $baseline = $run->capture(self::ROOT . 'C6gOld', self::GLOB);
        $result = $run->run(self::ROOT . 'C6g', self::GLOB, $baseline);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([
            [self::CYCLE, 'default', 'App\Billing\A', 'class:App\Orders\F', 'property_type', 9],
        ], $result->findings);
        self::assertCount(1, $result->staleEntries);
        self::assertStringContainsString('App\Billing\A', $result->staleEntries[0]);
        self::assertStringContainsString('class:App\Orders\B (property_type)', $result->staleEntries[0]);
    }

    #[Test]
    public function itBreachesBothSitesOfAnAcceptedCycleEdgeWithoutCountingAnotherPair(): void
    {
        $run = new ControlCaseRun(path: '.');
        $baseline = $run->capture(self::ROOT . 'C6gOld', self::GLOB);
        $case = self::ROOT . 'C6gGrowth';
        $result = $run->run($case, self::GLOB, $baseline);
        self::assertSame(2, $result->exitCode, $result->stderr);
        self::assertSame([], $result->staleEntries);
        self::assertEqualsCanonicalizing([
            [self::CYCLE, 'default', 'App\Billing\A', 'class:App\Orders\B', 'property_type', 9],
            [self::CYCLE, 'default', 'App\Billing\A', 'class:App\Orders\B', 'property_type', 10],
        ], $result->findings);
        self::assertSame(['breached', 'breached'], array_column($result->diagnostics, 'baselineVerdict'));
        self::assertSame($result->diagnostics[0]['occurrence'], $result->diagnostics[1]['occurrence']);
        foreach ($result->diagnostics as $row) {
            self::assertStringContainsString('2 class pairs', $row['recommendation']);
        }
        $text = $run->text($case, self::GLOB, $baseline);
        foreach ([9, 10] as $line) {
            self::assertSame(1, substr_count($text, "Edges.php:{$line}: error[architecture.group-cycle]"));
        }
    }

    #[Test]
    public function itDoesNotAcceptTheSecondC1bPairInTheSameDirection(): void
    {
        $run = new ControlCaseRun(path: '.');
        $baseline = $run->capture(self::ROOT . 'C1a', 'qmx.yaml');
        $result = $run->run(self::ROOT . 'C1b', 'qmx.yaml', $baseline);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $result->staleEntries);
        self::assertSame([
            [self::CHANNEL, 'default', 'App\Billing\Discounts', 'class:App\Orders\Channel', 'property_type', 16],
        ], $result->findings);
    }

    #[Test]
    public function itKeepsTheC2bSubjectViolationWhenOnlyTheRoleViolationWasAccepted(): void
    {
        $run = new ControlCaseRun(path: '.');
        $case = self::ROOT . 'C2b';
        $source = 'App\Commerce\Billing\Domain\Amount';
        $target = 'class:App\Commerce\Orders\Api\Checkout';
        $role = [self::CHANNEL, 'roles', $source, $target, 'property_type', 9];
        $subject = [self::CHANNEL, 'subjects', $source, $target, 'property_type', 9];
        self::assertSame([$role], $run->run($case, 'roles-only.yaml')->findings);
        $both = $run->run($case, 'views.yaml');
        self::assertEqualsCanonicalizing([$role, $subject], $both->findings);
        self::assertNotSame($both->diagnostics[0]['occurrence'], $both->diagnostics[1]['occurrence']);

        $result = $run->run($case, 'views.yaml', $run->capture($case, 'roles-only.yaml'));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $result->staleEntries);
        self::assertSame([$subject], $result->findings);
    }

    #[Test]
    public function itAcceptsTheSameC2bEdgeAcrossTwoShorthandConfigsSharingDefault(): void
    {
        $run = new ControlCaseRun(path: '.');
        $case = self::ROOT . 'C2b';
        foreach (['qmx.yaml' => 'domain', 'subjects.yaml' => 'billing'] as $config => $layer) {
            $before = $run->run($case, $config);
            self::assertSame([
                [self::CHANNEL, 'default', 'App\Commerce\Billing\Domain\Amount', 'class:App\Commerce\Orders\Api\Checkout', 'property_type', 9],
            ], $before->findings);
            self::assertStringContainsString('Layer "' . $layer . '" must not depend', $before->diagnostics[0]['message']);
        }
        $result = $run->run($case, 'subjects.yaml', $run->capture($case, 'qmx.yaml'));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $result->staleEntries);
        self::assertSame([], $result->findings);
    }

    #[Test]
    public function itDetectsBothSidesOfTheC6aSwapAtConstantDebtCount(): void
    {
        $run = new ControlCaseRun(path: '.');
        $baseline = $run->capture(self::ROOT . 'C6aOld', 'qmx.yaml');
        $result = $run->run(self::ROOT . 'C6a', 'qmx.yaml', $baseline);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([
            [self::CHANNEL, 'default', 'App\Billing\E', 'class:App\Orders\F', 'property_type', 16],
        ], $result->findings);
        self::assertCount(1, $result->staleEntries);
        self::assertStringContainsString('App\Billing\A', $result->staleEntries[0]);
        self::assertStringContainsString('class:App\Orders\B (property_type)', $result->staleEntries[0]);
    }

    #[Test]
    public function itPromotesBothC6bSitesAndPrintsTheirDistinctLines(): void
    {
        $run = new ControlCaseRun(path: '.');
        $case = self::ROOT . 'C6b';
        $baseline = $run->capture(self::ROOT . 'C6bOld', 'qmx.yaml');
        $result = $run->run($case, 'qmx.yaml', $baseline);
        self::assertSame(2, $result->exitCode, $result->stderr);
        self::assertSame([], $result->staleEntries);
        self::assertEqualsCanonicalizing([
            [self::CHANNEL, 'default', 'App\Billing\A', 'class:App\Orders\B', 'property_type', 9],
            [self::CHANNEL, 'default', 'App\Billing\A', 'class:App\Orders\B', 'property_type', 10],
        ], $result->findings);
        self::assertSame(['error', 'error'], array_column($result->diagnostics, 'severity'));
        self::assertSame(['breached', 'breached'], array_column($result->diagnostics, 'baselineVerdict'));
        $text = $run->text($case, 'qmx.yaml', $baseline);
        self::assertSame(1, substr_count($text, 'Edges.php:9: error[architecture.layer-violation]'));
        self::assertSame(1, substr_count($text, 'Edges.php:10: error[architecture.layer-violation]'));
    }

    #[Test]
    public function itReportsOnlyTheC6dBackEdgeOverFiftyAllowedPairs(): void
    {
        $run = new ControlCaseRun();
        $previous = $run->graph(self::ROOT . 'C6dOld', 'qmx.yaml')['edges'];
        $current = $run->graph(self::ROOT . 'C6d', 'qmx.yaml')['edges'];
        self::assertCount(50, $previous);
        self::assertCount(51, $current);
        self::assertEqualsCanonicalizing($previous, array_values(array_filter(
            $current,
            static fn(array $edge): bool => $edge['source'] !== 'App\Orders\Checkout',
        )));
        $old = $run->run(self::ROOT . 'C6dOld', 'qmx.yaml');
        self::assertSame(0, $old->exitCode, $old->stderr);
        self::assertSame([], $old->findings);
        $result = $run->run(self::ROOT . 'C6d', 'qmx.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([
            [self::CHANNEL, 'default', 'App\Orders\Checkout', 'class:App\Billing\Amount', 'property_type', 83],
        ], $result->findings);
        $advice = $result->diagnostics[0]['recommendation'];
        foreach (['Observed cycle', 'Return path:', '50 class pairs', 'App\Billing\Rate0', 'App\Orders\Cart0', 'Edges.php:11'] as $part) {
            self::assertStringContainsString($part, $advice);
        }
    }

    #[Test]
    public function itReportsEveryC6dPairWhenTheAllowedBackEdgeClosesTheCycle(): void
    {
        $run = new ControlCaseRun();
        self::assertSame([], $run->run(self::ROOT . 'C6dOld', self::GLOB)->findings);
        $result = $run->run(self::ROOT . 'C6d', self::GLOB);
        self::assertSame(0, $result->exitCode, $result->stderr);
        $expected = [[self::CYCLE, 'default', 'App\Orders\Checkout', 'class:App\Billing\Amount', 'property_type', 83]];
        for ($rate = 0; $rate < 5; ++$rate) {
            for ($cart = 0; $cart < 10; ++$cart) {
                $expected[] = [
                    self::CYCLE, 'default', 'App\Billing\Rate' . $rate, 'class:App\Orders\Cart' . $cart,
                    'property_type', 11 + 14 * $rate + $cart,
                ];
            }
        }
        self::assertEqualsCanonicalizing($expected, $result->findings);
        self::assertCount(51, array_unique(array_column($result->diagnostics, 'occurrence')));
        foreach ($result->diagnostics as $row) {
            self::assertStringContainsString($row['line'] === 83 ? '1 class pair' : '50 class pairs', $row['recommendation']);
        }
    }
}
