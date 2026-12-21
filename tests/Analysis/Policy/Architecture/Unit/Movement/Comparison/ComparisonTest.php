<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Movement\Comparison;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyLocationInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\Assignments;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\Comparison;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\ComparisonResult;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\NewObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MovementPreparation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MovementResults;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingBasis;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingOrigin;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use WeakReference;

#[CoversClass(ArchitecturePolicy::class)]
#[CoversClass(Assignments::class)]
#[CoversClass(Comparison::class)]
#[CoversClass(ComparisonResult::class)]
#[CoversClass(MoveObservation::class)]
#[CoversClass(NewObservation::class)]
#[CoversClass(MovementPreparation::class)]
#[CoversClass(MovementResults::class)]
#[CoversClass(ViewBinding::class)]
final class ComparisonTest extends TestCase
{
    private MovementResults $results;

    private MovementPreparation $movement;

    protected function setUp(): void
    {
        $this->results = new MovementResults();
    }

    #[Test]
    public function itReusesThePreparedHeadAndReleasesThePreviousGraphBeforePublicationIsRead(): void
    {
        $child = self::fact('App\Child', 'Child.php');
        $parent = self::fact('App\ParentType', 'Parent.php');
        $extends = $this->extendsEdge($child, 'App\ParentType');
        $base = $this->graph([$child, $parent], [$extends, $this->extendsEdge($parent, 'Lib\RootType')]);
        $weak = WeakReference::create($base);
        $head = $this->graph([$parent, $child], [$extends]);
        $policy = $this->prepare($head);
        $prepared = $policy->getPreparedConfiguration();
        $status = $this->movement->compare($base, $head, ['Parent.php' => null], MovementSelection::Both);
        unset($base);
        // PHPUnit's invocation history can point back to the stub.
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertSame($prepared, $policy->getPreparedConfiguration());
        self::assertTrue($status->isComplete());
        $result = $this->current();
        self::assertSame($status, $result->status);
        self::assertCount(4, $result->moves);
        $indirect = array_values(array_filter($result->moves, static fn(MoveObservation $move): bool => $move->entry->origin === PairingOrigin::Indirect));
        self::assertSame(['ancestry', 'location'], array_column($indirect, 'view'));
        self::assertSame(['derived', 'app'], array_column($indirect, 'before'));
        self::assertSame([null, 'app'], array_column($indirect, 'after'));
        self::assertSame([false, false], array_column($indirect, 'uncertain'));
        $failure = MovementStatus::unavailable('install-conflict');
        self::assertSame($failure, $this->movement->unavailableComparison($failure));
        self::assertSame($failure, $this->current()->status);
        self::assertSame([], $this->current()->moves);
        self::assertSame($prepared, $policy->getPreparedConfiguration());
        $this->movement->clearComparison();
        self::assertNull($this->results->current());
        self::assertSame($prepared, $policy->getPreparedConfiguration());
        self::assertTrue($this->movement->compare($head, $head, [], MovementSelection::Both)->isComplete());
    }

    #[Test]
    public function itUsesDifferentInstallReadersForTheSameParentName(): void
    {
        $child = self::fact('App\Child', 'Child.php');
        $edges = [$this->extendsEdge($child, 'Lib\ParentType')];
        $head = $this->graph([$child], $edges);
        $base = $this->graph([$child], $edges);
        $current = self::createStub(ExternalSupertypeSourceInterface::class);
        $previous = self::createStub(ExternalSupertypeSourceInterface::class);
        foreach ([$current, $previous] as $source) {
            $source->method('isConfigured')->willReturn(true);
        }
        $current->method('supertypesOf')->willReturn(ExternalSupertypes::notPlaced());
        $previous->method('supertypesOf')->willReturnCallback(static fn(string $name): ExternalSupertypes => new ExternalSupertypes(
            true,
            $name,
            ClassType::Class_,
            $name === 'Lib\ParentType' ? 'Lib\RootType' : null,
            [],
            [],
            false,
            false,
            null,
        ));
        $this->prepare($head, install: $current, previous: $previous);
        $this->movement->compare($base, $head, [], MovementSelection::Moves);
        $move = $this->current()->moves[0];
        self::assertSame('derived', $move->before);
        self::assertTrue($move->uncertain);
        self::assertSame(['unknown-move-assignment' => 1], $this->current()->status->reasons);
    }

    #[Test]
    public function itLimitsAssignmentDoubtToSelectedPopulationsAndCountsAmbiguousOriginsOnce(): void
    {
        $pair = self::fact('App\Kept', 'Pair.php');
        $new = self::fact('App\Added', 'New.php');
        $import = self::fact('App\Imported', 'Import.php');
        $head = $this->graph([$pair, $new, $import], [$this->extendsEdge($new, 'Lib\Missing')]);
        $base = $this->graph([$pair], [$this->extendsEdge($pair, 'Lib\Missing')]);
        $this->prepare($head);
        foreach (MovementSelection::cases() as $selection) {
            $status = $this->movement->compare($base, $head, ['New.php' => null, 'Import.php' => false], $selection);
            $result = $this->current();
            self::assertSame('partial', $status->status);
            self::assertSame([$import], array_column($result->ambiguous, 'head'));
            self::assertSame(1, $status->reasons['boundary-import']);
            if ($selection === MovementSelection::NewDeclarations) {
                self::assertSame([], $result->moves);
                self::assertArrayNotHasKey('unknown-move-assignment', $status->reasons);
            } else {
                self::assertSame([true, false], array_column($result->moves, 'uncertain'));
                self::assertSame(1, $status->reasons['unknown-move-assignment']);
            }
            if ($selection === MovementSelection::Moves) {
                self::assertSame([], $result->additions);
                self::assertArrayNotHasKey('unknown-new-assignment', $status->reasons);
            } else {
                self::assertCount(1, $result->additions);
                self::assertSame($new, $result->additions[0]->entry->head);
                self::assertSame(['ancestry' => false, 'location' => 'app'], $result->additions[0]->assignments);
                self::assertSame(1, $status->reasons['unknown-new-assignment']);
            }
        }
    }

    #[Test]
    public function itWithholdsOnlyTheAffectedViewAndUsesOnlyHeadWitnessesForAdditions(): void
    {
        $kept = self::fact('App\Kept', 'Kept.php');
        $new = self::fact('Other\NewType', 'Added.php');
        $witness = self::fact('App\Module\Sales\Item', 'Witness.php');
        $cut = $this->extendsEdge($witness, 'Lib\Missing');
        $section = ['views' => [
            'modules' => ['layers' => [[
                'name' => 'module-{module}', 'patterns' => ['App\Module\{module}\**'],
                'match' => 'all', 'extends' => ['Lib\RootType'],
            ]]],
            'location' => ['layers' => [['name' => 'app', 'patterns' => ['App']]]],
        ]];
        $policy = $this->prepare($this->graph([]), $section);
        foreach ([true, false] as $headCut) {
            $head = $this->graph([$kept, $new, $witness], $headCut ? [$cut] : []);
            $base = $this->graph([$kept, $witness], $headCut ? [] : [$cut]);
            $policy->prepare($head, [$kept->logical->symbolPath, $new->logical->symbolPath, $witness->logical->symbolPath]);
            $changed = ['Added.php' => null, 'Witness.php' => null];
            $status = $this->movement->compare($base, $head, $changed, MovementSelection::Both);
            self::assertSame(2, $status->reasons['unknown-move-assignment']);
            self::assertSame([true, false, true, false], array_column($this->current()->moves, 'uncertain'));
            self::assertSame(['modules' => $headCut ? false : null, 'location' => null], $this->current()->additions[0]->assignments);
            self::assertSame(!$headCut, $this->movement->compare($base, $head, $changed, MovementSelection::NewDeclarations)->isComplete());
        }
    }

    #[Test]
    public function itComparesAnUnchangedClassWhenOnlyADeletedTemplateWitnessChanged(): void
    {
        $kept = self::fact('App\Shared', 'Shared.php');
        $deleted = self::fact('App\order\Domain\Item', 'Item.php');
        $head = $this->graph([$kept]);
        $this->prepare($head, ['layers' => [[
            'name' => '{module}-domain',
            'patterns' => ['App\{module}\Domain\**', 'App'],
            'match' => 'all',
        ]]]);
        $base = $this->graph([$kept, $deleted]);
        self::assertTrue($this->movement->compare($base, $head, [], MovementSelection::Moves)->isComplete());
        $move = $this->current()->moves[0];
        self::assertSame(PairingOrigin::Indirect, $move->entry->origin);
        self::assertSame('order-domain', $move->before);
        self::assertNull($move->after);
        self::assertFalse($move->uncertain);
    }

    #[Test]
    public function itPairsOriginalNamesButMatchesTheLogicalSpellingOnEachSide(): void
    {
        $old = self::fact('Lib\Kept', 'Old.php')->withLogicalClass(new LogicalClassPath(SymbolPath::fromClassFqn('App\Before')));
        $new = self::fact('lib\kept', 'New.php')->withLogicalClass(new LogicalClassPath(SymbolPath::fromClassFqn('Other\After')));
        $head = $this->graph([$new]);
        $this->prepare($head);
        $this->movement->compare($this->graph([$old]), $head, ['New.php' => null], MovementSelection::Both);
        $move = $this->current()->moves[1];
        self::assertSame(PairingBasis::FoldedFqn, $move->entry->basis);
        self::assertSame('app', $move->before);
        self::assertNull($move->after);
        self::assertFalse($move->uncertain);
    }

    #[Test]
    public function itReportsBothDuplicateCountsIndependentlyOfTheSampleLimit(): void
    {
        $duplicates = [];
        for ($i = 0; $i < 7; ++$i) {
            $duplicates[] = self::fact('App\Type' . $i, $i . '.php');
            $duplicates[] = self::fact('App\type' . $i, 'other' . $i . '.php');
        }
        $head = $this->graph($duplicates);
        $this->prepare($head);
        foreach (MovementSelection::cases() as $selection) {
            $status = $this->movement->compare($this->graph($duplicates), $head, [], $selection);
            self::assertSame('unavailable', $status->status);
            self::assertSame(['duplicate-base-declaration' => 7, 'duplicate-head-declaration' => 7], $status->reasons);
            self::assertCount(5, $status->samples);
            self::assertSame([], $this->current()->additions);
            self::assertSame([], $this->current()->moves);
            self::assertSame([], $this->current()->ambiguous);
        }
    }

    #[Test]
    public function itIsolatesPreviousExpansionOverflowAtTheFirstBindingOfTheNextTemplate(): void
    {
        $kept = self::fact('App\order\Domain\Item', 'Item.php');
        $deleted = self::fact('App\order\Api\Controller', 'Controller.php');
        $head = $this->graph([$kept]);
        $base = $this->graph([$kept, $deleted]);
        $policy = $this->prepare($head, [
            'max_expanded_layers' => 1,
            'layers' => [
                ['name' => '{module}-domain', 'patterns' => ['App\{module}\Domain\**']],
                ['name' => '{module}-api', 'patterns' => ['App\{module}\Api\**']],
            ],
        ]);
        $prepared = $policy->getPreparedConfiguration();
        $status = $this->movement->compare($base, $head, [], MovementSelection::Both);
        self::assertSame('unavailable', $status->status);
        self::assertSame(['base-expansion-refused' => 1], $status->reasons);
        self::assertSame($prepared, $policy->getPreparedConfiguration());
        self::assertSame([], $this->current()->moves);

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('"{module}-api" reached distinct binding 1 (cumulative 2');
        $policy->prepare($base, [$kept->logical->symbolPath, $deleted->logical->symbolPath]);
    }

    #[Test]
    public function itKeepsHeadExpansionRefusalsFatalAndIsolatesPreviousRefusals(): void
    {
        $head = $this->graph([]);
        $collision = self::fact('App\order\Domain\Item', 'Item.php');
        $base = $this->graph([$collision]);
        $policy = $this->prepare($head, ['layers' => [
            ['name' => 'order-domain', 'patterns' => ['Legacy']],
            ['name' => '{module}-domain', 'patterns' => ['App\{module}\Domain\**']],
        ]]);
        $prepared = $policy->getPreparedConfiguration();
        $status = $this->movement->compare($base, $head, [], MovementSelection::NewDeclarations);
        self::assertSame(['base-expansion-refused' => 1], $status->reasons);
        self::assertSame('unavailable', $status->status);
        self::assertSame($prepared, $policy->getPreparedConfiguration());
        try {
            $policy->prepare($base, [$collision->logical->symbolPath]);
            self::fail('A head expansion refusal must propagate.');
        } catch (ConfigurationRefusal) {
            self::assertNull($policy->getPreparedConfiguration());
            self::assertNull($this->results->current());
        }
        $this->expectException(LogicException::class);
        $this->movement->compare($head, $head, [], MovementSelection::Both);
    }

    #[Test]
    public function itReleasesThePreparedHeadEvenWhenReplacementFails(): void
    {
        $head = $this->graph([]);
        $policy = $this->prepare($head);
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $weak = WeakReference::create($prepared);
        unset($prepared);
        $this->movement->emptyComparison();
        try {
            $policy->replace(self::createStub(ResolvedArchitecturePolicyInterface::class));
            self::fail('Only the architecture factory can supply a replacement.');
        } catch (LogicException) {
            self::assertNull($policy->getPreparedConfiguration());
            self::assertNull($weak->get());
            self::assertNull($this->results->current());
        }
        $this->expectException(LogicException::class);
        $this->movement->compare($head, $head, [], MovementSelection::Both);
    }

    #[Test]
    public function itDoesNotAdmitAHeadWithoutDeclaredLayers(): void
    {
        $head = $this->graph([]);
        $policy = $this->prepare($head);
        $this->movement->emptyComparison();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::compose()));
        $policy->prepare($head, []);
        self::assertFalse($policy->hasDeclaredLayers());
        self::assertNull($this->results->current());
        $this->expectException(LogicException::class);
        $this->movement->compare($head, $head, [], MovementSelection::Both);
    }

    #[Test]
    public function itSeparatesInactiveEmptyAndFailedInvocations(): void
    {
        $head = $this->graph([]);
        $policy = $this->prepare($head);
        self::assertNull($this->results->current());
        self::assertTrue($this->movement->emptyComparison()->isComplete());
        self::assertSame([], $this->current()->moves);
        $policy->inspect($head, [], SymbolPath::fromClassFqn('App\Thing'), false);
        self::assertNull($this->results->current());
        $this->movement->emptyComparison();
        $policy->reset();
        self::assertNull($this->results->current());
        $policy->prepare($head, []);
        $this->movement->emptyComparison();
        try {
            $this->movement->compare($head, $this->graph([]), [], MovementSelection::Both);
            self::fail('A different head cannot use the prepared views.');
        } catch (LogicException) {
            self::assertNull($this->results->current());
        }
        $this->expectException(LogicException::class);
        $this->movement->unavailableComparison(new MovementStatus('partial', ['unknown' => 1]));
    }

    private function current(): ComparisonResult
    {
        $result = $this->results->current();
        self::assertNotNull($result);

        return $result;
    }

    /** @param array<string, mixed>|null $section */
    private function prepare(
        DependencyGraphInterface $head,
        ?array $section = null,
        ?ExternalSupertypeSourceInterface $install = null,
        ?ExternalSupertypeSourceInterface $previous = null,
    ): ArchitecturePolicy {
        $this->movement = new MovementPreparation($this->results, $previous);
        $policy = new ArchitecturePolicy(install: $install, movement: $this->movement);
        $document = ArchitectureDocument::file($section ?? ['views' => [
            'ancestry' => ['layers' => [['name' => 'derived', 'extends' => ['Lib\RootType']]]],
            'location' => ['layers' => [['name' => 'app', 'patterns' => ['App']]]],
        ]]);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved($document));
        $policy->prepare($head, array_map(static fn(ClassLikeDeclaration $fact): SymbolPath => $fact->logical->symbolPath, $head->getClassLikeDeclarations()));

        return $policy;
    }

    /**
     * @param list<ClassLikeDeclaration> $facts
     * @param list<Dependency> $edges
     */
    private function graph(array $facts, array $edges = []): DependencyGraphInterface
    {
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassLikeDeclarations')->willReturn($facts);
        $graph->method('getDeclarationDependencies')->willReturn($edges);

        return $graph;
    }

    private function extendsEdge(ClassLikeDeclaration $source, string $parent): Dependency
    {
        return Dependency::ofKind(
            $source->declaration,
            new LogicalClassPath(SymbolPath::fromClassFqn($parent)),
            DependencyType::Extends,
            self::createStub(DependencyLocationInterface::class),
        );
    }

    private static function fact(string $name, string $file): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString($file), DeclarationOrdinal::fromRank(0));

        return ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
    }
}
