<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotExplainCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(ArchitecturePolicy::class)]
#[CoversClass(CheckCommand::class)]
#[CoversClass(SnapshotAssignmentCommand::class)]
#[CoversClass(SnapshotExplainCommand::class)]
final class MembershipTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';

    #[Test]
    public function itAssignsTheSameC2aClassInBothViews(): void
    {
        $run = new ControlCaseRun();
        $case = self::ROOT . 'C2a';
        $source = 'App\Commerce\Billing\Domain\Amount';
        self::assertSame('domain', $run->assigned($case, 'qmx.yaml', $source, 'roles'));
        self::assertSame('billing', $run->assigned($case, 'qmx.yaml', $source, 'subjects'));
    }

    #[Test]
    public function itKeepsC3aChildrenWithTheirDeclaredOwner(): void
    {
        $run = new ControlCaseRun();
        $case = self::ROOT . 'C3a';
        foreach ([
            'Returns\Parcel' => 'returns',
            'Refunds\Credit' => 'returns',
            'Codes\Code' => 'codes',
            'Lines\Line' => 'orders',
            'Order' => 'orders',
        ] as $class => $layer) {
            self::assertSame($layer, $run->assigned($case, 'qmx.yaml', 'App\\Orders\\' . $class), $class);
        }
        self::assertSame([], $run->run($case, 'qmx.yaml')->findings);
    }

    #[Test]
    public function itRejectsC3bAsUnreachableWhenTheWildcardStopsAtDomain(): void
    {
        $run = new ControlCaseRun(path: '.');
        $case = self::ROOT . 'C3b';
        $answer = $run->explain($case, 'qmx.yaml', 'App\Billing\Domain\Amount');
        self::assertNull($answer['assignment']['assigned']);
        self::assertSame([], $answer['assignment']['undecided']['items']);
        self::assertSame('domain', $answer['layers']['items'][0]['layer']);
        self::assertSame('DoesNotMatch', $answer['layers']['items'][0]['positive']);
        self::assertSame('App\*\Domain', $answer['layers']['items'][0]['alternatives']['items'][0]['value']);
        $result = $run->run($case, 'qmx.yaml');
        self::assertSame(2, $result->exitCode, $result->stderr);
        self::assertSame([
            ['architecture.unreachable-layer', 'default', '(project)', null, null, null],
        ], $result->findings);
        self::assertStringContainsString('Layer "domain" was never matched', $result->diagnostics[0]['message']);
    }

    #[Test]
    public function itSeparatesC3cShadowCoverageAndAnalysedDeclarations(): void
    {
        $run = new ControlCaseRun(path: '.');
        $case = self::ROOT . 'C3c';
        $ignored = $run->run($case, 'qmx.yaml');
        self::assertSame(2, $ignored->exitCode, $ignored->stderr);
        $shadow = ['architecture.potential-shadow', 'default', '(project)', null, null, null];
        $unreachable = ['architecture.unreachable-layer', 'default', '(project)', null, null, null];
        self::assertSame([$shadow, $unreachable], $ignored->findings);
        self::assertStringContainsString('shadows layer "codes"', $ignored->diagnostics[0]['message']);
        self::assertStringContainsString('Layer "codes" was never matched', $ignored->diagnostics[1]['message']);

        $covered = $run->run($case, 'coverage.yaml');
        self::assertSame(2, $covered->exitCode, $covered->stderr);
        self::assertEqualsCanonicalizing([
            ['architecture.coverage-gap', 'default', '(project)', null, null, null],
            $shadow,
            ['architecture.unassigned-class', 'default', '(project)', null, null, null],
            $unreachable,
        ], $covered->findings);
        $rows = array_column($covered->diagnostics, null, 'channel');
        $gap = $rows['architecture.coverage-gap']['message'];
        self::assertStringContainsString('0 edge(s) with unmatched source layer, 1 edge(s) with unmatched target layer', $gap);
        self::assertStringContainsString('External\Port', $rows['architecture.coverage-gap']['recommendation']);
        self::assertSame([
            'App\Orders\Order' => 'External\Port',
            // Full evidence retains the implicit interface outside the policy graph.
            'App\Other\Status' => 'UnitEnum',
        ], array_column($run->graph($case, 'qmx.yaml')['edges'], 'target', 'source'));
        $unassigned = $rows['architecture.unassigned-class'];
        self::assertSame(1, $unassigned['metricValue']);
        self::assertStringContainsString('App\Other\Status', $unassigned['recommendation']);
    }
}
