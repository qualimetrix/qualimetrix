<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

#[CoversClass(CircularDependencyRule::class)]
#[CoversClass(BaselineGenerateCommand::class)]
#[CoversClass(CheckCommand::class)]
final class AcceptedCyclesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const array CYCLE = ['architecture.circular-dependency', null, '(project)', null, null, null];

    #[Test]
    public function itAcceptsTheC6eShortcutInsideAnExistingCycle(): void
    {
        $run = new ControlCaseRun(path: '.');
        $old = self::ROOT . 'C6eOld';
        $case = self::ROOT . 'C6e';
        $before = $run->run($old, 'qmx.yaml');
        $after = $run->run($case, 'qmx.yaml');
        self::assertSame([self::CYCLE], $before->findings);
        self::assertSame([self::CYCLE], $after->findings);
        self::assertSame('Circular dependency (3 classes): A → B → C → A', $before->diagnostics[0]['message']);
        self::assertSame('Circular dependency (3 classes): A → C → A', $after->diagnostics[0]['message']);

        $result = $run->run($case, 'qmx.yaml', $run->capture($old, 'qmx.yaml'));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $result->findings);
        self::assertSame([], $result->staleEntries);
    }

    #[Test]
    public function itReplacesBothC6fCyclesWithOneFindingWhosePathOmitsTheJoiningEdge(): void
    {
        $run = new ControlCaseRun(path: '.');
        $old = self::ROOT . 'C6fOld';
        $before = $run->run($old, 'qmx.yaml');
        self::assertSame([self::CYCLE, self::CYCLE], $before->findings);
        self::assertEqualsCanonicalizing([
            'Circular dependency (2 classes): A → B → A',
            'Circular dependency (2 classes): C → D → C',
        ], array_column($before->diagnostics, 'message'));

        $result = $run->run(self::ROOT . 'C6f', 'qmx.yaml', $run->capture($old, 'qmx.yaml'));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([self::CYCLE], $result->findings);
        self::assertNull($result->diagnostics[0]['baselineVerdict']);
        self::assertSame('Circular dependency (4 classes): A → B → A', $result->diagnostics[0]['message']);
        self::assertCount(2, $result->staleEntries);
        foreach ($before->diagnostics as $cycle) {
            self::assertIsString($cycle['occurrence']);
            self::assertStringContainsString('architecture.circular-dependency [' . $cycle['occurrence'] . ']', implode("\n", $result->staleEntries));
        }
    }
}
