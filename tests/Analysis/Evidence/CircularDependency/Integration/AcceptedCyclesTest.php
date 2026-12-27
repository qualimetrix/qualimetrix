<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseOutcome;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(CircularDependencyRule::class)]
#[CoversClass(BaselineGenerateCommand::class)]
#[CoversClass(CheckCommand::class)]
final class AcceptedCyclesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const array CYCLE = ['architecture.circular-dependency', null, '(project)', null, null, null];
    private const string EDGE = 'architecture.cycle-edge';
    private const array SHORTCUT = [self::EDGE, null, 'App\Billing\A', 'class:App\Billing\C', 'property_type', 10];
    private const array RING = [
        [self::EDGE, null, 'App\Billing\A', 'class:App\Billing\B', 'property_type', 9],
        [self::EDGE, null, 'App\Billing\B', 'class:App\Billing\C', 'property_type', 14],
        [self::EDGE, null, 'App\Billing\C', 'class:App\Billing\A', 'property_type', 19],
    ];

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'ratchet' => ['ratchet'];
        yield 'suppress' => ['suppress'];
    }

    #[Test]
    public function itSelectsClassSitesIndependentlyAndChargesOnlyTheComponent(): void
    {
        $case = self::ROOT . 'C6e';
        $summary = new ControlCaseRun(path: '.', rules: ['architecture.circular-dependency:project']);
        $sites = new ControlCaseRun(path: '.', rules: [self::EDGE]);
        $both = new ControlCaseRun(path: '.', rules: ['architecture.circular-dependency']);
        $component = $summary->run($case, 'qmx.yaml');
        self::assertSame([self::CYCLE], $component->findings);
        self::assertSame(120, $component->diagnostics[0]['techDebtMinutes']);
        $edges = $sites->run($case, 'qmx.yaml');
        self::assertCount(4, $edges->findings);
        foreach ($edges->diagnostics as $edge) {
            self::assertSame(self::EDGE, $edge['channel']);
            self::assertSame(0, $edge['techDebtMinutes']);
            self::assertSame('warning', $edge['severity']);
            self::assertStringContainsString('example path:', $edge['recommendation']);
            self::assertStringNotContainsString('uses as property type', $edge['recommendation']);
        }
        $all = $both->run($case, 'qmx.yaml');
        self::assertEqualsCanonicalizing([self::CYCLE, ...$edges->findings], $all->findings);
        self::assertSame(120, array_sum(array_column($all->diagnostics, 'techDebtMinutes')));
        $text = $sites->text($case, 'qmx.yaml');
        self::assertSame(1, substr_count($text, 'Class cycle (3 classes)'));
        self::assertSame(1, substr_count($text, 'App\Billing\A → App\Billing\B (uses as property type)'));
    }

    #[Test]
    #[DataProvider('modes')]
    public function itReportsOnlyTheC6eShortcutInsideAnAcceptedCycle(string $mode): void
    {
        $run = new ControlCaseRun(path: '.');
        $old = self::ROOT . 'C6eOld';
        $case = self::ROOT . 'C6e';
        $before = $run->run($old, 'qmx.yaml');
        $after = $run->run($case, 'qmx.yaml');
        self::assertEqualsCanonicalizing([self::CYCLE, ...self::RING], $before->findings);
        self::assertEqualsCanonicalizing([
            self::CYCLE,
            self::RING[0],
            self::SHORTCUT,
            [self::EDGE, null, 'App\Billing\B', 'class:App\Billing\C', 'property_type', 15],
            [self::EDGE, null, 'App\Billing\C', 'class:App\Billing\A', 'property_type', 20],
        ], $after->findings);
        self::assertSame(['Circular dependency (3 classes): A → B → C → A. architecture.cycle-edge: 3 identities, 3 sites.'], array_column(self::summaries($before), 'message'));
        self::assertSame(['Circular dependency (3 classes): A → C → A. architecture.cycle-edge: 4 identities, 4 sites.'], array_column(self::summaries($after), 'message'));

        $result = $run->run($case, 'qmx.yaml', self::capture($old, $mode));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([self::SHORTCUT], $result->findings);
        self::assertSame('no-entry', $result->diagnostics[0]['baselineVerdict']);
        self::assertSame([], $result->staleEntries);
    }

    #[Test]
    #[DataProvider('modes')]
    public function itKeepsFourAcceptedSitesAndReportsBothJoiningEdgesWhenC6fMerges(string $mode): void
    {
        $run = new ControlCaseRun(path: '.');
        $old = self::ROOT . 'C6fOld';
        $before = $run->run($old, 'qmx.yaml');
        $pairs = [
            [self::EDGE, null, 'App\Orders\A', 'class:App\Orders\B', 'property_type', 9],
            [self::EDGE, null, 'App\Orders\B', 'class:App\Orders\A', 'property_type', 14],
            [self::EDGE, null, 'App\Orders\C', 'class:App\Orders\D', 'property_type', 20],
            [self::EDGE, null, 'App\Orders\D', 'class:App\Orders\C', 'property_type', 25],
        ];
        $joining = [
            [self::EDGE, null, 'App\Orders\B', 'class:App\Orders\C', 'property_type', 15],
            [self::EDGE, null, 'App\Orders\D', 'class:App\Orders\A', 'property_type', 26],
        ];
        self::assertEqualsCanonicalizing([self::CYCLE, self::CYCLE, ...$pairs], $before->findings);
        self::assertEqualsCanonicalizing([
            'Circular dependency (2 classes): A → B → A. architecture.cycle-edge: 2 identities, 2 sites.',
            'Circular dependency (2 classes): C → D → C. architecture.cycle-edge: 2 identities, 2 sites.',
        ], array_column(self::summaries($before), 'message'));

        $case = self::ROOT . 'C6f';
        self::assertEqualsCanonicalizing([self::CYCLE, ...$pairs, ...$joining], $run->run($case, 'qmx.yaml')->findings);
        $result = $run->run($case, 'qmx.yaml', self::capture($old, $mode));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertEqualsCanonicalizing([self::CYCLE, ...$joining], $result->findings);
        self::assertSame(['no-entry', 'no-entry', 'no-entry'], array_column($result->diagnostics, 'baselineVerdict'));
        self::assertSame(['Circular dependency (4 classes): A → B → A. architecture.cycle-edge: 6 identities, 6 sites.'], array_column(self::summaries($result), 'message'));
        self::assertCount(2, $result->staleEntries);
        foreach (self::summaries($before) as $cycle) {
            self::assertIsString($cycle['occurrence']);
            self::assertStringContainsString('architecture.circular-dependency [' . $cycle['occurrence'] . ']', implode("\n", $result->staleEntries));
        }
    }

    #[Test]
    #[DataProvider('modes')]
    public function itHonoursThePreUpgradeComponentWithoutAcceptingItsSites(string $mode): void
    {
        $case = self::ROOT . 'C6eOld';
        $baseline = self::capture($case, $mode, self::withoutEdges());
        $bytes = file_get_contents($baseline);
        self::assertIsString($bytes);
        $document = json_decode($bytes, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(15, $document['version']);
        // Freeze the project entry from before the site channel existed.
        self::assertEquals(['project:' => [[
            'channel' => self::CYCLE[0],
            'occurrence' => '7579094b28b4e41d',
            'magnitudes' => [3],
            ...($mode === 'suppress' ? ['mode' => 'suppress'] : []),
        ]]], $document['entries']);

        $result = (new ControlCaseRun(path: '.'))->run($case, 'qmx.yaml', $baseline);
        self::assertEqualsCanonicalizing(self::RING, $result->findings);
        self::assertSame([], $result->staleEntries);
        self::assertSame($bytes, file_get_contents($baseline));
    }

    #[Test]
    #[DataProvider('modes')]
    public function itLeavesDisabledSitesUnmeasuredAndReusesTheirAcceptanceWhenEnabled(string $mode): void
    {
        $run = new ControlCaseRun(path: '.');
        $baseline = self::capture(self::ROOT . 'C6eOld', $mode);
        $case = self::ROOT . 'C6e';
        $config = self::withoutEdges();
        self::assertSame([self::CYCLE], $run->run($case, $config)->findings);
        $disabled = $run->run($case, $config, $baseline);
        self::assertSame([], $disabled->findings);
        self::assertSame([], $disabled->staleEntries);
        self::assertStringContainsString('3 baseline entries were not measured by this run: producer-not-measured', $disabled->stderr);

        $enabled = $run->run($case, 'qmx.yaml', $baseline);
        self::assertSame([self::SHORTCUT], $enabled->findings);
        self::assertSame([], $enabled->staleEntries);
        self::assertStringNotContainsString('were not measured', $enabled->stderr);
    }

    /** @return array<int, array<string, mixed>> */
    private static function summaries(ControlCaseOutcome $result): array
    {
        return array_filter($result->diagnostics, static fn(array $row): bool => $row['channel'] === self::CYCLE[0]);
    }

    private static function withoutEdges(): string
    {
        $config = \constant('QMX_TEST_PROCESS_ROOT') . '/cycles-' . bin2hex(random_bytes(12)) . '.yaml';
        self::assertNotFalse(file_put_contents($config, <<<'YAML'
            cache: { enabled: false }
            parallel: { workers: 0 }
            rules:
              architecture.circular-dependency:
                report-edges: false
            YAML));

        return $config;
    }

    private static function capture(string $case, string $mode, string $config = 'qmx.yaml'): string
    {
        $baseline = \constant('QMX_TEST_PROCESS_ROOT') . '/cycles-' . bin2hex(random_bytes(12)) . '.json';
        $cwd = getcwd();
        self::assertIsString($cwd);
        self::assertTrue(chdir($case));
        try {
            $command = (new ContainerFactory())->create()->get(BaselineGenerateCommand::class);
            self::assertInstanceOf(BaselineGenerateCommand::class, $command);
            $tester = new CommandTester($command);
            $tester->execute([
                'baseline' => $baseline,
                'paths' => ['.'],
                '--config' => $config,
                '--only-rule' => ['architecture.*'],
                '--mode' => $mode,
            ]);
            self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

            return $baseline;
        } finally {
            chdir($cwd);
        }
    }
}
