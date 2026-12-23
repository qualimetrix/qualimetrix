<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Contract\Observation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\EntryReach;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(EntryReach::class)]
final class EntryReachTest extends TestCase
{
    private const array ROWS = ['Z' => '00', 'D' => '00', 'C' => '00', 'B' => '0?', 'A' => '?1'];

    #[Test]
    public function itWithholdsOnlyTheSecondWaveFromTheCompleteComplement(): void
    {
        $entries = ['roots' => ['A'], 'possible' => ['B']];
        self::assertSame($entries, EntryReach::roots(self::ROWS));
        foreach (self::graphs() as $graph) {
            self::assertSame(
                $entries + ['uncertain' => ['B', 'D'], 'unreached' => ['Z'], 'gap' => true],
                EntryReach::classify($graph, self::ROWS, true, new ReachWork()),
            );
        }
    }

    #[Test]
    public function itDoesNotRevisitPossibleRootsAlreadyReachedByAProvenRoot(): void
    {
        foreach (self::graphs(true) as $graph) {
            // Five declarations, six occurrences, five discoveries and six adjacency inspections.
            self::assertSame(
                ['roots' => ['A'], 'possible' => ['B'], 'uncertain' => [], 'unreached' => ['Z'], 'gap' => false],
                EntryReach::classify($graph, self::ROWS, true, new ReachWork(22)),
            );
        }
    }

    #[Test]
    public function itWithholdsAbsenceWhenCollectionIsIncompleteOrNoRootIsProven(): void
    {
        foreach (self::graphs() as $graph) {
            foreach ([[false, self::ROWS], [true, ['A' => '00'] + self::ROWS], [true, ['A' => '00', 'B' => '00'] + self::ROWS]] as [$complete, $rows]) {
                $result = EntryReach::classify($graph, $rows, $complete, new ReachWork(1));
                self::assertTrue($result['gap']);
                self::assertSame([], $result['unreached']);
                self::assertSame([], $result['uncertain']);
            }
        }
    }

    #[Test]
    public function itRefusesTheWholeAnswerWhenTheFinalGapDoesNotFit(): void
    {
        foreach (self::graphs() as $graph) {
            EntryReach::classify($graph, self::ROWS, true, new ReachWork(22));
            try {
                EntryReach::classify($graph, self::ROWS, true, new ReachWork(21));
                self::fail('Expected a refusal before the second gap.');
            } catch (ReachLimit $limit) {
                self::assertSame('work', $limit->dimension);
            }
        }
    }

    /** @return iterable<DependencyFactsInterface> */
    private static function graphs(bool $bridge = false): iterable
    {
        $file = RelativePath::fromString('file.php');
        $facts = $paths = $edges = [];
        foreach (self::ROWS as $name => $_) {
            $paths[$name] = DeclarationPath::of(SymbolPath::fromClassFqn($name), $file, DeclarationOrdinal::fromRank(0));
            $facts[] = ClassLikeDeclaration::of($paths[$name], ClassType::Class_, false, false);
        }
        $pairs = [['A', 'C'], ['B', 'D'], ['D', 'B'], ['D', 'C'], ['D', 'External']];
        if ($bridge) {
            $pairs[] = ['C', 'B'];
        }
        foreach ($pairs as $i => [$from, $to]) {
            $edges[] = Dependency::ofKind(
                $paths[$from],
                new LogicalClassPath(SymbolPath::fromClassFqn($to)),
                DependencyType::New_,
                new DependencyLocation($file, $i + 1),
            );
        }
        $resolver = new UnplacedExternalClassSpelling();
        $build = (new DependencyGraphBuilder($resolver))->buildObserved($edges, $facts);
        yield $build->graph;
        self::assertNotNull($build->input);
        $observation = GraphObservation::capture($build->input, $resolver, \PHP_INT_MAX, \PHP_INT_MAX);
        self::assertNotNull($observation);
        yield $observation->facts();
    }
}
