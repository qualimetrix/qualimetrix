<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Movement;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\ComparisonResult;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\NewObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeOptions;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MovementResults;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingBasis;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingOrigin;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventPopulation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventText;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\HeadSites;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(MembershipChangeRule::class)]
#[CoversClass(NewDeclarationRule::class)]
#[CoversClass(EventPopulation::class)]
#[CoversClass(EventText::class)]
#[CoversClass(HeadSites::class)]
final class MovementRulesTest extends TestCase
{
    #[Test]
    public function itIndexesExactHeadSitesOnceAndKeepsMoveHintsDistinctFromNewSites(): void
    {
        $base = self::fact('Old', "old\n\xFF.php");
        $head = self::fact('Moved');
        $new = self::fact('Added', type: ClassType::Enum_);
        $pair = new PairingEntry($head, PairingBasis::SingleDeclarationRename, PairingOrigin::Direct, $base);
        $addition = new PairingEntry($new, PairingBasis::NewDeclaration, PairingOrigin::Direct);
        $results = new MovementResults();
        $results->publish(new ComparisonResult(new MovementStatus('complete'), [
            new MoveObservation($pair, 'roles', null, 'unassigned'),
            new MoveObservation($pair, 'areas', 'UI', null),
            new MoveObservation($pair, 'stable', null, null),
            new MoveObservation($pair, 'fixed', 'UI', 'UI'),
        ], [new NewObservation($addition, ['roles' => 'unknown', 'areas' => null])]));
        $metrics = $this->createMock(MetricRepositoryInterface::class);
        $metrics->expects(self::once())->method('allClassDeclarations')->willReturn([
            self::site($head, 17),
            self::site($new, 17),
            self::site(self::fact('Moved', 'other.php'), 77),
        ]);
        $session = new PopulationSession(static fn(): bool => true);
        $context = new AnalysisContext($metrics, populationSession: $session);
        $moves = (new MembershipChangeRule(new MembershipChangeOptions(), $results))->analyze($context);
        $added = (new NewDeclarationRule(new NewDeclarationOptions(reportNew: true), $results))->analyze($context);

        self::assertCount(2, $moves);
        self::assertSame('roles', $moves[0]->view());
        self::assertSame('areas', $moves[1]->view());
        self::assertSame(Severity::Warning, $moves[0]->severity);
        self::assertSame($head->declaration, $moves[0]->subject->declarationPath());
        self::assertSame('src/Types.php:17', $moves[0]->location->toString());
        self::assertFalse($moves[0]->location->precise);
        self::assertStringContainsString('class App\Old in old\n%FF.php (unassigned)', $moves[0]->message);
        self::assertStringContainsString('class App\Moved in src/Types.php (layer "unassigned")', $moves[0]->message);
        self::assertStringContainsString('single-declaration-rename', $moves[0]->message);
        self::assertStringContainsString('direct change', $moves[0]->message);
        self::assertEquals(OccurrenceKey::semantic('architecture.membership-change', [
            'view' => 'roles', 'base' => $base->declaration->toCanonical(), 'before' => false, 'after' => 'unassigned',
        ]), $moves[0]->occurrenceKey);

        self::assertCount(1, $added);
        self::assertSame(Severity::Info, $added[0]->severity);
        self::assertSame($new->declaration, $added[0]->subject->declarationPath());
        self::assertSame('src/Types.php:17', $added[0]->location->toString());
        self::assertTrue($added[0]->location->precise);
        self::assertNull($added[0]->view());
        self::assertStringContainsString('new enum App\Added', $added[0]->message);
        self::assertStringContainsString('roles: layer "unknown"; areas: unassigned', $added[0]->message);
        self::assertEquals(OccurrenceKey::semantic('architecture.new-declaration', ['head' => $new->declaration->toCanonical()]), $added[0]->occurrenceKey);
        foreach ([...$moves, ...$added] as $event) {
            self::assertStringContainsString('analysed working context', $event->message);
            self::assertNull($event->threshold);
            self::assertNull($event->metricValue);
            self::assertNull($event->dependencyTarget);
        }
        self::assertSame([MembershipChangeRule::NAME => 4, NewDeclarationRule::NAME => 1], array_column($session->freeze()->judgedCounts(), 'count', 'producer'));
        self::assertSame([], $session->freeze()->abstentions());
    }

    #[Test]
    public function itKeepsIdentityAcrossLineChangesAndUsesTheCurrentContextForLocations(): void
    {
        $head = self::fact('Port', type: ClassType::Interface_);
        $base = self::fact('Port', 'previous.php');
        $pair = new PairingEntry($head, PairingBasis::FoldedFqn, PairingOrigin::Direct, $base);
        $results = new MovementResults();
        $results->publish(new ComparisonResult(new MovementStatus('complete'), [
            new MoveObservation($pair, 'roles', 'UI', 'API'),
        ]));
        $rule = new MembershipChangeRule(new MembershipChangeOptions(), $results);
        $fingerprints = [];
        foreach ([11, 42, null] as $line) {
            $metrics = self::createStub(MetricRepositoryInterface::class);
            $metrics->method('allClassDeclarations')->willReturn([
                self::site($base, 7),
                new SymbolInfo(MetricSubject::declaration($head->declaration), $head->declaration->file, $line),
            ]);
            [$event] = $rule->analyze(new AnalysisContext($metrics));
            self::assertSame($line, $event->location->line);
            self::assertFalse($event->location->precise);
            self::assertStringContainsString('class App\Port in previous.php', $event->message);
            self::assertStringContainsString('interface App\Port in src/Types.php', $event->message);
            $fingerprints[] = $event->getFingerprint();
        }
        self::assertCount(1, array_unique($fingerprints));
    }

    #[Test]
    public function itCountsUncertainPairsOnceAndUnknownAssignmentsOnlyWhereObserved(): void
    {
        $head = self::fact('Child');
        $pair = new PairingEntry($head, PairingBasis::FoldedFqn, PairingOrigin::Indirect, $head);
        $new = new PairingEntry(self::fact('Fresh'), PairingBasis::NewDeclaration, PairingOrigin::Direct);
        $ambiguous = new PairingEntry(self::fact('Imported'), PairingBasis::BoundaryImport, PairingOrigin::Direct);
        $results = new MovementResults();
        $results->publish(new ComparisonResult(new MovementStatus('partial', [
            'boundary-import' => 1, 'unknown-move-assignment' => 2, 'unknown-new-assignment' => 1,
        ]), [
            new MoveObservation($pair, 'areas', false, false),
            new MoveObservation($pair, 'roles', 'A', false),
            new MoveObservation($pair, 'packages', 'A', 'B'),
        ], [new NewObservation($new, ['areas' => false, 'roles' => 'A', 'packages' => false])], [$ambiguous]));
        $session = new PopulationSession(static fn(): bool => true);
        $context = new AnalysisContext(new InMemoryMetricRepository(), populationSession: $session);
        $moves = (new MembershipChangeRule(new MembershipChangeOptions(), $results))->analyze($context);
        $added = (new NewDeclarationRule(new NewDeclarationOptions(reportNew: true), $results))->analyze($context);
        self::assertCount(1, $moves);
        self::assertSame('packages', $moves[0]->view());
        self::assertStringContainsString('indirect change in an unchanged file', $moves[0]->message);
        self::assertCount(1, $added);
        self::assertStringContainsString('areas: unknown; roles: layer "A"; packages: unknown', $added[0]->message);
        self::assertSame('src/Types.php', $added[0]->location->toString());
        self::assertFalse($added[0]->location->precise);
        $population = $session->freeze();
        self::assertSame(1, $population->judgedCount());
        $gaps = $population->abstentions();
        self::assertSame(['assignments-certain', 'pairing-certain', 'assignments-certain', 'pairing-certain'], array_column($gaps, 'gate'));
        self::assertSame([2, 1, 1, 1], array_column($gaps, 'count'));
        self::assertCount(2, $gaps[0]->examples);
        foreach ($gaps as $gap) {
            self::assertTrue($gap->dataGap);
            self::assertSame('declaration', $gap->unit);
        }
    }

    #[Test]
    public function itDistinguishesUnavailableFromInactiveAndProvenEmptyWithoutReadingSites(): void
    {
        $results = new MovementResults();
        $moves = new MembershipChangeRule(new MembershipChangeOptions(), $results);
        $new = new NewDeclarationRule(new NewDeclarationOptions(reportNew: true), $results);
        $metrics = $this->createMock(MetricRepositoryInterface::class);
        $metrics->expects(self::never())->method('allClassDeclarations');
        foreach ([null, new MovementStatus('complete'), MovementStatus::unavailable('input'), null] as $status) {
            $results->clear();
            if ($status !== null) {
                $results->publish(new ComparisonResult($status));
            }
            $session = new PopulationSession(static fn(): bool => true);
            $context = new AnalysisContext($metrics, populationSession: $session);
            self::assertSame([], $moves->analyze($context));
            self::assertSame([], $new->analyze($context));
            self::assertSame([], (new NewDeclarationRule(new NewDeclarationOptions(), $results))->analyze($context));
            self::assertSame([], (new MembershipChangeRule(new MembershipChangeOptions(false), $results))->analyze($context));
            $population = $session->freeze();
            self::assertSame(0, $population->judgedCount());
            self::assertSame($status?->status === 'unavailable' ? [MembershipChangeRule::NAME => 1, NewDeclarationRule::NAME => 1] : [], array_column($population->abstentions(), 'count', 'producer'));
            foreach ($population->abstentions() as $gap) {
                self::assertSame('invocation', $gap->unit);
                self::assertSame('comparison-available', $gap->gate);
                self::assertTrue($gap->dataGap);
            }
        }
    }

    private static function site(ClassLikeDeclaration $fact, int $line): SymbolInfo
    {
        return new SymbolInfo(MetricSubject::declaration($fact->declaration), $fact->declaration->file, $line);
    }

    private static function fact(string $name, string $file = 'src/Types.php', ClassType $type = ClassType::Class_): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::forClass('App', $name), RelativePath::fromString($file), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, $type, false, false);
    }
}
