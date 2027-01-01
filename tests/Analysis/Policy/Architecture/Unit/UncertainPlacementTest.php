<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\DeclaredSpellings;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\UncertainPlacement;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\PhysicalDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootAnswer;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootGaps;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootWork;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewPlacement;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(UncertainPlacement::class)]
#[CoversClass(DeclaredSpellings::class)]
#[CoversClass(PhysicalDeclarations::class)]
final class UncertainPlacementTest extends TestCase
{
    private const string FILE = 'src/Invoice.php';
    private const array OTHER = ['name' => 'other', 'patterns' => ['**']];
    private const array TRUSTED = ['name' => 'trusted', 'implements' => ['\\Trusted']];
    private const array TEMPLATE = ['name' => 'module-{m}', 'patterns' => ['{m}\\**']];

    #[Test]
    public function itCannotCertifyASubstitutedBaseAndPreservesAnIndependentBreachInTheSameFile(): void
    {
        $invoice = self::body('Invoice');
        $bad = self::body('BAD');
        $base = self::body('Base', 'lib/Base.php');
        $trusted = self::body('Trusted', 'lib/Trusted.php');
        $edges = [
            Dependency::ofKind($invoice->declaration, $base->logical, DependencyType::Extends, Location::none()),
            Dependency::ofKind($base->declaration, $trusted->logical, DependencyType::Implements, Location::none()),
        ];
        $section = [
            'layers' => [['name' => 'bad', 'patterns' => ['class(BAD)']], self::TRUSTED, self::OTHER],
            'required_roots' => ['src' => ['trusted']],
        ];
        foreach ([[$invoice, $bad], [$bad, $invoice]] as $pair) {
            $bodies = [...$pair, $base, $trusted];
            $control = $this->judge($section, $bodies, $edges, problem: null);
            self::assertSame([], $control->reasons);
            self::assertCount(1, $control->breaches);
            $answer = $this->judge($section, $bodies, $edges);
            self::assertCount(1, $answer->reasons);
            self::assertStringContainsString('Invoice', $answer->reasons[0]);
            self::assertCount(1, $answer->breaches);
            self::assertStringContainsString('BAD', $answer->breaches[0]->message);
            self::assertNotNull($control->breaches[0]->occurrenceKey);
            self::assertSame($control->breaches[0]->occurrenceKey->value, $answer->breaches[0]->occurrenceKey?->value);
        }
    }

    #[Test]
    public function itKeepsBuiltinMatchingIndependentOfAnUnverifiedGraph(): void
    {
        foreach (['DATETIME', 'datetime', 'DateTime'] as $name) {
            foreach (['DateTime' => 'builtin', 'DATETIME' => 'other'] as $pattern => $expected) {
                $layers = [['name' => 'builtin', 'patterns' => ["class($pattern)"]], self::OTHER];
                self::assertSame([$expected], self::owners($layers, $name));
            }
        }
    }

    #[Test]
    public function itUsesThePhysicalSpellingAsAnUpperBoundOnlyForVerifiedInputs(): void
    {
        $upper = self::body('A', 'lib/Base.php');
        $lower = self::body('a')->withLogicalClass($upper->logical);
        $layers = [['name' => 'upper', 'patterns' => ['class(A)']], self::OTHER];
        foreach ([[$upper, $lower], [$lower, $upper]] as $bodies) {
            foreach (['upper', 'other'] as $allowed) {
                $section = ['layers' => $layers, 'required_roots' => ['src' => [$allowed]]];
                $uncertain = $this->judge($section, $bodies);
                self::assertCount(1, $uncertain->reasons);
                self::assertSame([], $uncertain->breaches);
                $proved = $this->judge($section, $bodies, files: ['lib/Base.php' => 'analyzed']);
                self::assertSame([], $proved->reasons);
                self::assertCount($allowed === 'upper' ? 0 : 1, $proved->breaches);
                $ordinary = $this->judge($section, $bodies, problem: null);
                self::assertSame([], $ordinary->reasons);
                self::assertCount($allowed === 'upper' ? 0 : 1, $ordinary->breaches);
            }
        }
    }

    #[Test]
    public function itUsesOriginalLayerOrderEvenWhenATemplateHadNoWitness(): void
    {
        $static = ['name' => 'first', 'patterns' => ['class(A)']];
        foreach ([self::TRUSTED, self::TEMPLATE] as $entry) {
            $name = $entry['name'];
            self::assertSame([$name, 'first'], self::owners([$entry, $static], 'A'));
            self::assertSame(['first'], self::owners([$static, $entry], 'A'));
            self::assertSame([$name, null], self::owners([$entry], 'A'));
        }
        $long = 'App\\VeryLongClassName';
        self::assertSame(['other'], self::owners([self::OTHER, self::TEMPLATE], $long));
        self::assertSame(['module-{m}', 'other'], self::owners([self::TEMPLATE, self::OTHER], $long));
    }

    #[Test]
    public function itKeepsCaseSensitiveCriteriaAndExclusionsOpenBeyondTheSpellingLimit(): void
    {
        $name = 'App\\VeryLongName';
        foreach ([
            ['patterns' => ['class(APP\\VERYLONGNAME)']],
            ['suffix' => ['NAME']],
            ['patterns' => ['**'], 'exclude' => ['suffix' => ['NAME']]],
            ['patterns' => ['**'], 'exclude' => ['patterns' => ['APP\\**']]],
        ] as $criteria) {
            self::assertSame(['candidate', null], self::owners([['name' => 'candidate'] + $criteria], $name));
        }
        self::assertSame(['other'], self::owners([
            ['name' => 'unrelated', 'patterns' => ['Library\\**'], 'suffix' => ['Service']],
            self::OTHER,
        ], $name));
    }

    #[Test]
    public function itNeverTreatsMissingGraphFactsAsNegativeEvidence(): void
    {
        foreach (['implements', 'extends', 'attributes', 'member_attributes'] as $criterion) {
            $test = [$criterion => ['App\\Trusted']];
            self::assertSame(['candidate', 'other'], self::owners([['name' => 'candidate'] + $test, self::OTHER], 'A'));
            self::assertSame(['candidate', 'other'], self::owners([
                ['name' => 'candidate', 'patterns' => ['class(A)'], 'exclude' => $test], self::OTHER,
            ], 'A'));
            self::assertSame(['other'], self::owners([
                ['name' => 'candidate', 'patterns' => ['class(B)'], 'match' => 'all'] + $test, self::OTHER,
            ], 'A'));
        }
    }

    #[Test]
    public function itKeepsTheBudgetLocalToOneDeclaration(): void
    {
        $section = [
            'layers' => [['name' => 'bad', 'patterns' => ['class(BAD)']], self::OTHER],
            'required_roots' => ['src' => ['other']],
        ];
        foreach ([[self::body('a'), self::body('BAD')], [self::body('BAD'), self::body('a')]] as $pair) {
            $answer = $this->judge($section, $pair, limit: 3);
            self::assertCount(1, $answer->reasons);
            self::assertStringContainsString('cannot bound', $answer->reasons[0]);
            self::assertStringContainsString('Local placement scan (up to 3 units)', $answer->reasons[0]);
            self::assertCount(1, $answer->breaches);
            self::assertStringContainsString('BAD', $answer->breaches[0]->message);
        }
    }

    #[Test]
    public function itBoundsCaseVariantsAndKeepsBothUniformVerdicts(): void
    {
        self::assertSame(['A\\BC', 'A\\Bc', 'A\\bC'], iterator_to_array(DeclaredSpellings::candidates('A\\bC')));
        self::assertSame(['ÉA', 'Éa'], iterator_to_array(DeclaredSpellings::candidates('Éa')));
        self::assertSame([null], iterator_to_array(DeclaredSpellings::candidates('abcdefghi')));
        $section = [
            'layers' => [['name' => 'upper', 'suffix' => ['A']], self::OTHER, self::TRUSTED],
            'required_roots' => ['src' => ['upper', 'other']],
        ];
        $allowed = $this->judge($section, [self::body('a')]);
        self::assertSame([], $allowed->reasons);
        self::assertSame([], $allowed->breaches);
        $section['required_roots']['src'] = ['trusted'];
        $forbidden = $this->judge($section, [self::body('a')]);
        self::assertSame([], $forbidden->reasons);
        self::assertCount(1, $forbidden->breaches);
    }

    /**
     * @param list<array<string, mixed>> $layers
     *
     * @return list<string|null>
     */
    private static function owners(array $layers, string $name): array
    {
        $view = self::view(['layers' => $layers]);
        [$owners] = UncertainPlacement::forEntries($view->entries());

        $result = $owners(SymbolPath::fromClassFqn($name));
        self::assertIsArray($result);
        return $result;
    }

    private static function body(string $name, string $file = self::FILE): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString($file), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
    }

    /** @param array<string, mixed> $section */
    private static function view(array $section): ViewDefinition
    {
        return (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section))->views->get('default');
    }

    /**
     * @param array<string, mixed> $section
     * @param list<ClassLikeDeclaration> $bodies
     * @param list<Dependency> $edges
     * @param array<string, 'analyzed'> $files
     */
    private function judge(array $section, array $bodies, array $edges = [], ?string $problem = 'Base.php changed', array $files = [], int $limit = 4096): RootAnswer
    {
        $views = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section))->views;
        $graph = AdjacencyGraphBuilder::builder()->build($edges, $bodies)->graph;
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph);
        $evidence = new RequiredRootEvidence(['src' => true], [self::FILE => 'analyzed'] + $files, [], supportProblem: $problem);
        $work = new RootWork();
        $index = PhysicalDeclarations::collect($context, $evidence, $work, new RootGaps([]));
        self::assertNotNull($index);
        $classes = array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies);
        [, $prepared] = (new ViewBinding($views))->bind($graph, $classes, null);
        $view = $prepared->get('default');
        [$owners, $layers] = $problem === null
            ? ViewPlacement::placement($view, $index->safe)
            : UncertainPlacement::forEntries($view->entries(), $limit);
        $answer = new RootAnswer('key', 'default', 'src', $view->declarations->requiredRoots, $work);
        $index->judge($owners, $layers, self::FILE, $answer);

        return $answer;
    }
}
