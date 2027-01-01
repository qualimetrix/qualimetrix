<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\HeaderSources;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootWork;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;

#[CoversClass(UncontestedFacts::class)]
#[CoversClass(HeaderSources::class)]
final class UncontestedFactsTest extends TestCase
{
    #[Test]
    public function itTraversesAllThreeInstalledRelationsAndKeepsIndependentEvidence(): void
    {
        $invoice = self::body('Invoice');
        $consumer = self::body('Consumer');
        $other = self::body('Other');
        $bodies = [
            $invoice, $consumer, $other, self::body('Base'), self::body('Marker', type: ClassType::Interface_),
            self::body('Mixin', true, ClassType::Trait_), self::body('Stable', type: ClassType::Interface_),
        ];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($invoice, 'Bridge'),
            self::edge($consumer, 'Wrapper', DependencyType::TraitUse),
            self::edge($other, 'Independent'),
        ], $bodies)->graph;
        $answers = [
            'Bridge' => new ExternalSupertypes(true, 'Bridge', ClassType::Class_, 'bASE', ['mARKER', 'sTABLE'], [], false, false, null),
            'Wrapper' => new ExternalSupertypes(true, 'Wrapper', ClassType::Trait_, null, [], ['Mixin'], false, false, null),
            'Independent' => new ExternalSupertypes(true, 'Independent', ClassType::Class_, null, ['Stable'], [], false, false, null),
        ];
        $source = new class ($answers) implements ExternalSupertypeSourceInterface {
            public int $reads = 0;

            /** @param array<string, ExternalSupertypes> $answers */
            public function __construct(private readonly array $answers) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                ++$this->reads;
                return $this->answers[$fqcn] ?? ExternalSupertypes::notPlaced();
            }
        };
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $accepted->build($invoice->logical->symbolPath);
        self::assertContains('Stringable', $accepted->build($consumer->logical->symbolPath)->interfaces);
        $original = $accepted->build($other->logical->symbolPath);
        $reads = $source->reads;
        $before = $accepted->observations();
        $conflicts = array_fill_keys(['base', 'marker', 'mixin'], true);
        $safe = (new UncontestedFacts($graph, $conflicts, AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($invoice->logical->symbolPath);
        self::assertSame(['Bridge', 'Base'], $answer->parentClasses);
        self::assertEqualsCanonicalizing(['Marker', 'Stable'], $answer->interfaces);
        self::assertEqualsCanonicalizing(['Base', 'Marker'], $answer->chainStopsAt());
        $trait = $safe->build($consumer->logical->symbolPath);
        self::assertFalse($trait->implicitStringableKnown);
        self::assertNotContains('Stringable', $trait->interfaces);
        self::assertSame($original, $safe->build($other->logical->symbolPath));
        self::assertTrue($original->interfacesKnown());
        self::assertSame($reads, $source->reads);
        self::assertSame($before, $accepted->observations());
    }

    #[Test]
    #[TestWith(['IntlDateFormatter', false])]
    #[TestWith(['IntlDateFormatter', true])]
    #[TestWith(['SimpleXMLElement', false])]
    #[TestWith(['SimpleXMLElement', true])]
    public function itUsesTheProjectMethodBeforeNestedTraitsAndPhp(string $name, bool $own): void
    {
        $consumer = self::body($name, $own);
        $outer = self::body('OuterTrait', type: ClassType::Trait_);
        $inner = self::body('InnerTrait', true, ClassType::Trait_);
        $bodies = [$consumer, $outer, $inner];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($consumer, 'OuterTrait', DependencyType::TraitUse),
            self::edge($outer, 'InnerTrait', DependencyType::TraitUse),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $consumer->logical->symbolPath;
        $ordinary = $accepted->build($path);
        self::assertSame($name === 'SimpleXMLElement', isset($ordinary->interfaceSet['Stringable']));
        $safe = new UncontestedFacts($graph, ['innertrait' => true], AssignmentWork::forPlacement());
        $answer = $safe->bindWitnesses($accepted)->build($path);
        self::assertSame($own, isset($answer->interfaceSet['Stringable']));
        self::assertSame($own, $answer->implicitStringableKnown);
        self::assertTrue($answer->parentChainKnown());
        self::assertSame([], $answer->parentClasses);
        self::assertTrue($answer->declarationAnalysed);
        self::assertSame($ordinary, $accepted->build($path));
    }

    #[Test]
    public function itCutsASingleGappedHeaderButKeepsIncomingAndDerivedNames(): void
    {
        $invoice = self::body('Invoice', true);
        $node = self::body('DOMNode');
        $child = self::body('DOMChildNode', type: ClassType::Interface_);
        $stringable = self::body('Stringable', type: ClassType::Interface_);
        $bodies = [$invoice, $node, $child, $stringable, self::body('Override')];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($invoice, 'DOMElement'),
            self::edge($node, 'Marked', DependencyType::Implements),
            self::edge($child, 'Marked'),
            self::edge($stringable, 'Marked'),
        ], $bodies)->graph;
        $accepted = new ClassContextFactory();
        $accepted->bindGraph($graph, self::paths($bodies));
        $path = $invoice->logical->symbolPath;
        self::assertContains('Marked', $accepted->build($path)->interfaces);
        $conflicts = array_fill_keys(['domnode', 'domchildnode', 'stringable', 'override'], true);
        $safe = (new UncontestedFacts($graph, $conflicts, AssignmentWork::forPlacement()))->bindWitnesses($accepted);
        $answer = $safe->build($path);
        self::assertSame(['DOMElement', 'DOMNode'], $answer->parentClasses);
        self::assertContains('DOMChildNode', $answer->interfaces);
        self::assertContains('Stringable', $answer->interfaces);
        self::assertNotContains('Marked', $answer->interfaces);
        self::assertEqualsCanonicalizing(['DOMNode', 'DOMChildNode', 'Stringable'], $answer->chainStopsAt());
        $override = $safe->build(SymbolPath::fromClassFqn('oVERRIDE'));
        self::assertSame('Override', $override->fqn);
        self::assertFalse($override->declarationAnalysed);
        self::assertSame([], $override->attributeFqns);
        self::assertSame([], $override->memberAttributeFqns);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsPriorAliasDoubtWithoutReadingOrCompletingEitherCache(bool $parentFirst): void
    {
        $a = self::body('A', true);
        $affected = self::body('Affected', true);
        $cold = self::body('Cold', true);
        $bodies = [$a, $affected, $cold, self::body('Dup', type: ClassType::Trait_)];
        $graph = AdjacencyGraphBuilder::builder()->build([
            self::edge($a, 'Lib\P'),
            self::edge($affected, 'Lib\P'),
            self::edge($affected, 'Dup', DependencyType::TraitUse),
            self::edge($cold, 'Missing'),
        ], $bodies)->graph;
        $source = $this->createMock(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->expects(self::once())->method('supertypesOf')->with('Lib\P')
            ->willReturn(new ExternalSupertypes(true, 'Lib\P', ClassType::Class_, null, [], [], false, true, null));
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths($bodies));
        $p = SymbolPath::fromClassFqn('Lib\P');
        if ($parentFirst) {
            $accepted->build($p);
        }
        $original = $accepted->build($a->logical->symbolPath);
        $accepted->build($affected->logical->symbolPath);
        $accepted->build($p);
        self::assertSame(!$parentFirst, $original->implicitStringableKnown);
        $before = $accepted->observations();
        $facts = new UncontestedFacts($graph, ['dup' => true], AssignmentWork::forPlacement());
        $safe = $facts->bindWitnesses($accepted);
        self::assertSame($safe, $facts->bindWitnesses($accepted));
        self::assertSame($original, $safe->build($a->logical->symbolPath));
        $rebuilt = $safe->build($affected->logical->symbolPath);
        self::assertSame(!$parentFirst, $rebuilt->implicitStringableKnown);
        self::assertContains('Stringable', $rebuilt->interfaces);
        self::assertSame(['Missing'], $safe->build($cold->logical->symbolPath)->chainStopsAt());
        self::assertSame($before, $accepted->observations());
    }

    #[Test]
    #[TestWith([10, 134217728])]
    #[TestWith([4000000, 100000])]
    public function itChargesTheObservedInstallationBeforeCopyingIt(int $entries, int $bytes): void
    {
        $body = self::body('A');
        $graph = AdjacencyGraphBuilder::builder()->build([self::edge($body, 'P')], [$body])->graph;
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturnCallback(static fn(string $name): ExternalSupertypes => $name === 'P'
            ? new ExternalSupertypes(true, 'P', ClassType::Class_, str_repeat('MiXeD', 30000), [], [], false, false, null)
            : ExternalSupertypes::unreadable('unavailable'));
        $accepted = new ClassContextFactory();
        $accepted->bindExternalSupertypeSource($source);
        $accepted->bindGraph($graph, self::paths([$body]));
        $accepted->build($body->logical->symbolPath);
        $facts = new UncontestedFacts($graph, ['a' => true], (new RootWork($entries, $bytes))->assignment);
        $this->expectException(AssignmentLimit::class);
        $facts->bindWitnesses($accepted);
    }

    private static function body(string $name, bool $own = false, ClassType $type = ClassType::Class_): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString("$name.php"), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, $type, $own, false);
    }

    private static function edge(ClassLikeDeclaration $body, string $target, DependencyType $type = DependencyType::Extends): Dependency
    {
        return Dependency::ofKind($body->declaration, new LogicalClassPath(SymbolPath::fromClassFqn($target)), $type, Location::none());
    }

    /**
     * @param list<ClassLikeDeclaration> $bodies
     *
     * @return list<SymbolPath>
     */
    private static function paths(array $bodies): array
    {
        return array_map(static fn(ClassLikeDeclaration $body) => $body->logical->symbolPath, $bodies);
    }
}
