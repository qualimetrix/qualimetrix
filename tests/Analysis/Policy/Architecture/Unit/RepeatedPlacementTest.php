<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\PlacementAlternatives;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\RepeatedFacts;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewPlacement;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(ViewPlacement::class)]
#[CoversClass(RepeatedFacts::class)]
#[CoversClass(PlacementAlternatives::class)]
final class RepeatedPlacementTest extends TestCase
{
    private const array TRUSTED = ['name' => 'trusted', 'implements' => ['\\Trusted']];
    private const array REGION = ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**']];
    private const array ORDERS = ['name' => 'orders', 'patterns' => ['App']];
    private const array EXCLUDE = ['exclude' => ['implements' => ['\\Trusted']]];
    private const array COMPLEMENT = [self::TRUSTED, self::REGION + self::EXCLUDE, self::ORDERS];

    /** @return iterable<string,array{list<array<string,mixed>>,list<string|null>}> */
    public static function policies(): iterable
    {
        $negative = ['name' => 'negative', 'patterns' => ['App\\Sales']] + self::EXCLUDE;
        $positive = self::REGION + ['implements' => ['\\Trusted'], 'match' => 'all'];
        yield 'forward' => [self::COMPLEMENT, ['trusted', 'region-Sales']];
        yield 'reverse' => [[$negative, $positive, self::ORDERS], ['negative', 'region-Sales']];
        yield 'static' => [[self::TRUSTED, $negative, self::ORDERS], ['trusted', 'negative']];
        yield 'static complement after failed template' => [[self::TRUSTED, $positive, self::ORDERS + self::EXCLUDE], ['trusted', 'orders']];
        yield 'same condition twice' => [[self::TRUSTED, $positive, self::ORDERS], ['trusted', 'orders']];
        yield 'contradiction' => [[$positive + self::EXCLUDE, self::ORDERS], ['orders']];
        yield 'no owner possible' => [[self::TRUSTED, $positive, ['name' => 'orders', 'patterns' => ['Other']]], ['trusted', null]];
        yield 'overlapping lists' => [[
            ['name' => 'trusted', 'implements' => ['\\Extra', '\\Trusted']],
            self::REGION + self::EXCLUDE, self::ORDERS,
        ], ['trusted', 'region-Sales']];
        yield 'independent' => [[self::TRUSTED, self::REGION + ['exclude' => ['implements' => ['\\Extra']]], self::ORDERS], ['trusted', 'region-Sales', 'orders']];
        yield 'all then any' => [[
            self::TRUSTED + ['match' => 'all', 'suffix' => ['Target']],
            self::REGION + ['exclude' => ['implements' => ['\\Trusted'], 'suffix' => ['Missing'], 'match' => 'any']],
            self::ORDERS,
        ], ['trusted', 'region-Sales']];
        yield 'sequential templates' => [[$positive, ['name' => 'late-{m}', 'patterns' => ['App\\{m}\\Target']] + self::EXCLUDE, self::ORDERS], ['region-Sales', 'late-Sales']];
    }

    /**
     * @param list<array<string,mixed>> $layers
     * @param list<string|null> $expected
     */
    #[Test]
    #[DataProvider('policies')]
    public function itAgreesWithAllConcreteCompletions(array $layers, array $expected): void
    {
        $union = [];
        foreach ([[], ['Trusted'], ['Extra'], ['Extra', 'Trusted']] as $answers) {
            foreach ($this->owners($layers, $answers) as $owner) {
                if (!\in_array($owner, $union, true)) {
                    $union[] = $owner;
                }
            }
        }
        self::assertEqualsCanonicalizing($expected, $union);
        foreach (['missing', 'duplicate', 'reverse'] as $mode) {
            self::assertSame($expected, $this->owners($layers, mode: $mode), $mode);
        }
    }

    #[Test]
    public function itKeepsTheUnrefinedEnvelopeWithoutLiveSupportAuthorization(): void
    {
        self::assertSame(['trusted', 'region-Sales', 'orders'], $this->owners(self::COMPLEMENT, supported: false));
        self::assertSame(['trusted', 'region-Sales'], $this->owners(self::COMPLEMENT));
    }

    #[Test]
    public function itDoesNotTreatAnIndependentOrSiblingWitnessAsTheSubjectsOwn(): void
    {
        $external = [
            self::TRUSTED,
            ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\Witness'], 'match' => 'all'] + self::EXCLUDE,
            self::ORDERS,
        ];
        self::assertSame(['trusted', 'region-Sales'], $this->owners($external, witness: 'Sales'));
        self::assertSame(['trusted', 'region-Sales', 'orders'], $this->owners($external, witness: 'Sales', uncertain: true));
        $siblings = [
            self::TRUSTED,
            ['name' => 'region-{m}', 'patterns' => ['App\\{m}\\**', 'App\\*\\*'], 'match' => 'all'] + self::EXCLUDE,
            self::ORDERS,
        ];
        self::assertSame(['trusted', 'region-Alpha'], $this->owners($siblings, witness: 'Alpha'));
        self::assertSame(['trusted', 'region-Alpha', 'region-Sales'], $this->owners($siblings, witness: 'Alpha', uncertain: true));
    }

    #[Test]
    public function itSeparatesAttributeSitesAndDoesNotBranchOnCopiesInOneList(): void
    {
        $facts = new RepeatedFacts(new ExpansionWork(AssignmentWork::forPlacement()));
        $class = $facts->disjunction(MatchedCriterionKind::Attribute, ['Marker', 'Marker']);
        $member = $facts->disjunction(MatchedCriterionKind::MemberAttribute, ['Marker']);
        self::assertSame(0, $facts->alternatives());
        $again = $facts->disjunction(MatchedCriterionKind::Attribute, ['Marker']);
        self::assertSame(2, $facts->alternatives());
        foreach ([0, 1] as $answer) {
            self::assertSame($class($answer), $again($answer));
            self::assertSame(CriterionOutcome::Undecidable, $member($answer));
        }
    }

    #[Test]
    public function itSkipsOnlyTheClassExceedingEightRepeatedAtoms(): void
    {
        $refine = ViewPlacement::refinement();
        foreach ([8, 9, 8] as $width) {
            $values = array_map(static fn(int $i): string => '\\I' . $i, range(1, $width));
            $layers = [
                ['name' => 'trusted', 'implements' => $values],
                self::REGION + ['exclude' => ['implements' => array_reverse($values)]],
                self::ORDERS,
            ];
            self::assertSame($width === 8 ? ['trusted', 'region-Sales'] : ['trusted', 'region-Sales', 'orders'], $this->owners($layers, refine: $refine));
        }
    }

    #[Test]
    public function itPreservesTheEnvelopeInEitherOrderWhenTheExpensiveClassExhaustsTheAllowance(): void
    {
        $values = array_map(static fn(int $i): string => '\\I' . $i, range(1, 8));
        $expensive = [
            ['name' => 'trusted', 'implements' => $values],
            self::REGION + ['exclude' => ['implements' => $values]],
            self::ORDERS,
        ];
        $safe = ['trusted', 'region-Sales', 'orders'];
        foreach ([[1000, 1000000], [100000, 25000]] as [$entries, $bytes]) {
            foreach ([true, false] as $cheapFirst) {
                $refine = (new PlacementAlternatives(new ExpansionWork(AssignmentWork::forPlacement($entries, $bytes))))->refine(...);
                if ($cheapFirst) {
                    self::assertSame(['trusted', 'region-Sales'], $this->owners(self::COMPLEMENT, refine: $refine));
                }
                self::assertSame($safe, $this->owners($expensive, mode: 'duplicate', refine: $refine));
                self::assertSame($safe, $this->owners(self::COMPLEMENT, refine: $refine));
                self::assertSame(['orders'], $this->owners([self::ORDERS], refine: $refine));
            }
        }
    }

    #[Test]
    public function itDiscardsPartialRefinementAndDoesNotRetryARefusedAllocation(): void
    {
        $runs = 0;
        $refused = false;
        $work = new AssignmentWork(100000, 10000000, static function (int $upcoming) use (&$runs, &$refused): void {
            self::assertFalse($refused);
            if (\in_array('union', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 6), 'function'), true) && ++$runs === 2) {
                $refused = true;
                throw new AssignmentLimit();
            }
        });
        $refine = (new PlacementAlternatives(new ExpansionWork($work)))->refine(...);
        foreach (['missing', 'duplicate'] as $mode) {
            self::assertSame(['trusted', 'region-Sales', 'orders'], $this->owners(self::COMPLEMENT, mode: $mode, refine: $refine));
        }
        self::assertSame(2, $runs);
    }

    private static function body(string $name, string $file): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString($file), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
    }

    /**
     * @param list<array<string,mixed>> $layers
     * @param list<string>|null $answers
     *
     * @return list<string|null>
     */
    private function owners(array $layers, ?array $answers = null, string $mode = 'missing', ?Closure $refine = null, ?string $witness = null, bool $uncertain = false, bool $supported = true): array
    {
        $target = self::body('App\\Sales\\Target', 'src/Target.php');
        $base = self::body('Base', 'lib/Base.php');
        $bodies = [$target];
        $edges = [Dependency::ofKind($target->declaration, $base->logical, DependencyType::Extends, Location::none())];
        if ($witness !== null) {
            $other = self::body("App\\$witness\\Witness", 'lib/Witness.php');
            $bodies[] = $other;
            if ($uncertain) {
                $edges[] = Dependency::ofKind($other->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('Unknown')), DependencyType::Extends, Location::none());
            }
        }
        if ($answers !== null || $mode !== 'missing') {
            $bodies[] = $base;
        }
        if ($mode !== 'missing') {
            $bodies[] = self::body('Base', 'lib/Other.php');
            if ($mode === 'reverse') {
                $bodies = array_reverse($bodies);
            }
        }
        foreach ($answers ?? ($mode === 'missing' ? [] : ['Trusted']) as $name) {
            $interface = self::body($name, "lib/$name.php");
            $bodies[] = ClassLikeDeclaration::of($interface->declaration, ClassType::Interface_, false, false);
            $edges[] = Dependency::ofKind($base->declaration, new LogicalClassPath(SymbolPath::fromClassFqn($name)), DependencyType::Implements, Location::none());
        }
        $graph = AdjacencyGraphBuilder::builder()->build($edges, $bodies)->graph;
        $policy = new ArchitecturePolicy();
        $document = ArchitectureDocument::file(['layers' => $layers, 'required_roots' => ['src' => ['orders']]]);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved($document));
        $policy->prepare($graph, array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies));
        $view = $policy->getPreparedConfiguration()?->get('default');
        self::assertNotNull($view);
        $facts = $mode === 'missing' ? null : new UncontestedFacts($graph, ['base' => true], AssignmentWork::forPlacement());
        $path = $target->logical->symbolPath;
        $ordinary = $view->registry()->possibleOwners($path);
        [$owners] = ViewPlacement::placement($view, $facts, $supported && $answers === null ? ($refine ?? ViewPlacement::refinement()) : null);
        $result = $owners($path);
        self::assertIsArray($result);
        self::assertSame($ordinary, $view->registry()->possibleOwners($path));
        return $result;
    }
}
