<?php

declare(strict_types=1);

namespace QmxFindingGate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use QmxFindingGate\DeclaredStructuralMaps;
use QmxFindingGate\Fs;
use QmxFindingGate\GateError;
use QmxFindingGate\Tsv;
use Symfony\Component\Yaml\Yaml;

/**
 * The declaration forms as tables: what a row must look like, what loading
 * refuses, and which rows are stale when nothing consumed them.
 */
final class DeclaredStructuralMapsTest extends TestCase
{
    private string $root;

    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__) . '/classes.php';
    }

    protected function setUp(): void
    {
        $this->root = Fs::temporaryDirectory('declarations-test-');
    }

    protected function tearDown(): void
    {
        Fs::removeRecursively($this->root);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function provideRefusedStructuralMaps(): iterable
    {
        yield 'an unknown document' => [['baseline', 'a', 'b', 'same', 'why'], '"document"'];
        yield 'an unknown shape' => [['config', 'a', 'b', 'list', 'why'], '"shape"'];
        yield 'a path that is no key path' => [['config', 'a..b', 'b', 'same', 'why'], 'not a dotted key path'];
        yield 'a move onto itself' => [['config', 'a.b', 'a.b', 'same', 'why'], 'onto itself'];
        yield 'a misdirected lift' => [['config', 'rules', 'architecture.views', 'view-refinement', 'why'], 'exact configuration paths'];
    }

    /** @param list<string> $row */
    #[Test]
    #[DataProvider('provideRefusedStructuralMaps')]
    public function itRefusesAStructuralMapRowItCouldNotApply(array $row, string $reason): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [$row]);

        $this->assertRefused(static fn(string $root): mixed => DeclaredStructuralMaps::load($root), $reason);
    }

    #[Test]
    public function itProjectsOnlyWitnessedArchitectureInputsAndCreditsOnlyTheirOwnCases(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'architecture.layers', 'architecture.layers', 'internal-access', 'Drop the witnessed exposure.'],
            ['config', 'architecture', 'architecture.views', 'view-refinement', 'Lift the witnessed parent.'],
            ['config', 'architecture.views.domains', 'architecture.views.domains', 'forbidden-reach', 'Drop the witnessed ban.'],
            ['config', 'architecture.entry_points', 'architecture.entry_points', 'unreached-declaration', 'Drop the witnessed roots and rule.'],
            ['config', 'rules', 'rules', 'efferent', 'Drop the witnessed limits.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $cases = ['internal-access', 'view-refinement', 'forbidden-reach', 'unreached-declaration', 'efferent'];
        foreach ($cases as $index => $case) {
            $input = Fs::read(\dirname(__DIR__, 3) . '/finding-gate/cases/' . $case . '/qmx.yaml');
            self::assertSame($input, $maps->reverseDocument('config', $input, 'other', 'qmx.yaml'));
            self::assertSame($input, $maps->reverseDocument('config', $input, $case, 'other.yaml'));
            $changed = str_replace(
                ['exposes: []', 'refines: contexts', 'via: unassigned', 'suffix: Controller', 'class: { warning: 5'],
                ['exposes: [Other]', 'refines: other', 'via: any', 'suffix: Command', 'class: { warning: 6'],
                $input,
            );
            $unmapped = $input . "  max_expanded_layers: 5\n";
            foreach ([[$changed, $changed], [$input, $changed], [$unmapped, $unmapped]] as [$text, $original]) {
                try {
                    $maps->reverseDocument('config', $text, $case, 'qmx.yaml', $original);
                    self::fail('An unwitnessed view input was translated.');
                } catch (GateError $error) {
                    self::assertStringContainsString('witnessed candidate input changed', $error->getMessage());
                }
            }
            self::assertCount(\count($cases) - $index, $maps->stale());
            $expected = Yaml::parse($input);
            if ($case === 'internal-access') {
                unset($expected['architecture']['layers'][1]['exposes']);
            } elseif ($case === 'view-refinement') {
                $expected['architecture'] = $expected['architecture']['views']['contexts'];
            } elseif ($case === 'efferent') {
                unset($expected['rules']['coupling.ce']);
            } elseif ($case === 'forbidden-reach') {
                unset($expected['architecture']['views']['domains']['forbid_reach']);
            } else {
                unset($expected['architecture'], $expected['rules']);
            }
            $projected = $maps->reverseDocument('config', $input, $case, 'qmx.yaml');
            self::assertStringContainsString('suppress_paths: []', $projected);
            self::assertEquals($expected, Yaml::parse($projected));
        }
        self::assertSame([], $maps->stale());
    }

    #[Test]
    public function itRetainsRootCoverageAndPermissionsWhenTranslatingDirectionUse(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'architecture', 'architecture', 'direction-use', 'Drop direction use only.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $input = Fs::read(\dirname(__DIR__, 3) . '/finding-gate/cases/direction-use/qmx.yaml');
        $expected = Yaml::parse($input);
        unset($expected['architecture']['require_use']);
        self::assertSame($input, $maps->reverseDocument('config', $input, 'other', 'qmx.yaml'));
        self::assertSame($expected, Yaml::parse($maps->reverseDocument('config', $input, 'direction-use', 'qmx.yaml')));
        self::assertSame([], $maps->stale());
        $this->expectException(GateError::class);
        $this->expectExceptionMessage('witnessed candidate input changed');
        $maps->reverseDocument('config', str_replace('orders', 'other', $input), 'direction-use', 'qmx.yaml');
    }

    #[Test]
    public function itProjectsOnlyWitnessedRootPoliciesInTheirOwnViews(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'architecture', 'architecture', 'required-root', 'Drop directory constraints.'],
            ['config', 'architecture.views', 'architecture.views', 'stale-root-exception', 'Drop the root and exception.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        foreach (['required-root', 'stale-root-exception'] as $index => $case) {
            $input = Fs::read(\dirname(__DIR__, 3) . '/finding-gate/cases/' . $case . '/qmx.yaml');
            self::assertSame($input, $maps->reverseDocument('config', $input, 'other', 'qmx.yaml'));
            self::assertSame($input, $maps->reverseDocument('config', $input, $case, 'other.yaml'));
            self::assertSame($input, $maps->reverseDocument('preset', $input, $case, 'qmx.yaml'));
            $changed = str_replace('src/Billing', 'src/Other', $input);
            foreach ([[$changed, $changed], [$input, $changed]] as [$text, $original]) {
                try {
                    $maps->reverseDocument('config', $text, $case, 'qmx.yaml', $original);
                    self::fail('An unwitnessed root policy was translated.');
                } catch (GateError $error) {
                    self::assertStringContainsString('witnessed candidate input changed', $error->getMessage());
                }
            }
            self::assertCount(2 - $index, $maps->stale());
            $expected = Yaml::parse($input);
            if ($case === 'required-root') {
                unset($expected['architecture']['required_roots']);
            } else {
                unset($expected['architecture']['views']['domains']['required_roots'], $expected['architecture']['views']['domains']['required_root_exceptions']);
            }
            self::assertSame($expected, Yaml::parse($maps->reverseDocument('config', $input, $case, 'qmx.yaml')));
        }
        self::assertSame([], $maps->stale());
    }

    #[Test]
    public function itDropsOnlyExplicitAllSelectionFromTheWitnessedNamespaceLimits(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'rules', 'rules', 'namespace-limits', 'Restore implicit all selection.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $input = Fs::read(\dirname(__DIR__, 3) . '/finding-gate/cases/namespace-limits/qmx.yaml');
        self::assertSame($input, $maps->reverseDocument('config', $input, 'other', 'qmx.yaml'));
        self::assertSame($input, $maps->reverseDocument('config', $input, 'namespace-limits', 'other.yaml'));
        self::assertCount(1, $maps->stale());
        $expected = Yaml::parse(str_replace("      selection: all\n", '', $input, $count));
        self::assertSame(2, $count);
        self::assertSame($expected, Yaml::parse($maps->reverseDocument('config', $input, 'namespace-limits', 'qmx.yaml')));
        self::assertSame([], $maps->stale());
        $this->expectException(GateError::class);
        $this->expectExceptionMessage('witnessed candidate input changed');
        $maps->reverseDocument('config', str_replace('selection: all', 'selection: named', $input), 'namespace-limits', 'qmx.yaml');
    }

    #[Test]
    public function itDropsOnlyEncapsulationFromTheWitnessedContractLeakCase(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'architecture.layers', 'architecture.layers', 'contract-leak', 'Drop signature encapsulation.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $input = Fs::read(\dirname(__DIR__, 3) . '/finding-gate/cases/contract-leak/qmx.yaml');
        self::assertSame($input, $maps->reverseDocument('config', $input, 'internal-access', 'qmx.yaml'));
        self::assertCount(1, $maps->stale());

        $projected = $maps->reverseDocument('config', $input, 'contract-leak', 'qmx.yaml');
        $expected = Yaml::parse($input);
        unset($expected['architecture']['layers'][0]['encapsulation']);
        self::assertEquals($expected, Yaml::parse($projected));
        self::assertSame([], $maps->stale());

        $this->expectException(GateError::class);
        $this->expectExceptionMessage('witnessed candidate input changed');
        $maps->reverseDocument('config', str_replace('signature', 'strict', $input), 'contract-leak', 'qmx.yaml');
    }

    #[Test]
    public function itMovesOriginalValuesSimultaneouslyWithoutInventingCredit(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'a', 'b', 'same', 'First original value.'],
            ['config', 'b', 'c', 'same', 'Second original value.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $text = $maps->reverseDocument('config', "b: 1\nc: 2\nneighbor: retained\n");
        self::assertStringContainsString('a: 1', $text);
        self::assertStringContainsString('b: 2', $text);
        self::assertStringContainsString('neighbor: retained', $text);
        self::assertSame([], $maps->stale());
        self::assertSame(["config\0a" => 1, "config\0b" => 1], $maps->firedRows());
        $parent = DeclaredStructuralMaps::load($this->root);
        $parent->creditRowsFiredElsewhere($maps->firedRows());
        self::assertSame([], $parent->stale());
    }

    #[Test]
    public function itPreservesIdleInputBytesAndKeepsTheMoveStale(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [['config', 'old', 'new', 'same', 'An unused move.']]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $original = "# Keep layout\r\nneighbor: 'retained'\r\n";
        self::assertSame($original, $maps->reverseDocument('config', $original));
        self::assertCount(1, $maps->stale());
        self::assertSame([], $maps->firedRows());
    }

    #[Test]
    public function itRefusesConflictingMovesWithoutCreditingThem(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [['config', 'old', 'new', 'same', 'Move a value.']]);
        $maps = DeclaredStructuralMaps::load($this->root);
        try {
            $maps->reverseDocument('config', "old: retained\nnew: 7\n");
            self::fail('A destination collision was accepted.');
        } catch (GateError $error) {
            self::assertStringContainsString('collides', $error->getMessage());
        }
        self::assertSame([], $maps->firedRows());
        foreach ([["unknown\0old" => 1], ["config\0old" => 0]] as $hits) {
            try {
                $maps->creditRowsFiredElsewhere($hits);
                self::fail('Invalid worker credit was accepted.');
            } catch (GateError $error) {
                self::assertStringContainsString('unknown or invalid', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itRefusesOverlappingSourcePathsInsteadOfApplyingARowTwice(): void
    {
        $this->write(DeclaredStructuralMaps::INDEX, DeclaredStructuralMaps::COLUMNS, [
            ['config', 'old', 'new', 'same', 'Move the parent.'],
            ['config', 'other', 'new.child', 'same', 'Move its child.'],
        ]);
        $maps = DeclaredStructuralMaps::load($this->root);
        $this->expectException(GateError::class);
        $this->expectExceptionMessage('disjoint');
        $maps->reverseDocument('config', "new:\n  child: 7\n");
    }

    /**
     * @param list<string> $columns
     * @param list<list<string>> $rows
     */
    private function write(string $file, array $columns, array $rows): string
    {
        $text = Tsv::render($columns, $rows);
        Fs::write($this->root . '/' . $file, $text);

        return $text;
    }

    /** @param callable(string): mixed $load */
    private function assertRefused(callable $load, string $reason): void
    {
        try {
            $load($this->root);
        } catch (GateError $error) {
            self::assertStringContainsString($reason, $error->getMessage());

            return;
        }

        self::fail('The declaration was accepted.');
    }
}
