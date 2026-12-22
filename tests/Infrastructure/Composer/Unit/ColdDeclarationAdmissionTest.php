<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use PhpParser\Node;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Infrastructure\Composer\ClassmapEntries;
use Qualimetrix\Infrastructure\Composer\ClassmapPath;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredClassLikeFactExtractor;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeParser;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

#[CoversClass(ClassmapEntries::class)]
#[CoversClass(DeclaredClassLikeFactExtractor::class)]
#[CoversClass(DeclaredSupertypeParser::class)]
final class ColdDeclarationAdmissionTest extends TestCase
{
    #[Test]
    public function itStopsBeforeVisitingTheChildrenOfTheFirstUnaffordableUnkeyedItem(): void
    {
        $budget = self::budget(3);
        $visitor = new ClassmapEntries(new ClassmapPath(), [], $budget);
        $item = $this->createMock(Node\ArrayItem::class);
        $item->key = null;
        $item->expects(self::exactly(3))->method('getSubNodeNames')->willReturn([]);
        $statement = new Node\Stmt\Return_(new Node\Expr\Array_(array_fill(0, 4096, $item)));

        $this->expectException(DeclarationObservationUnavailable::class);
        try {
            $visitor->collect([$statement]);
        } finally {
            self::assertTrue($budget->limitExceeded);
        }
    }

    #[Test]
    public function itPreservesNestedTraversalOrderAndTheFirstReadableClassmapPath(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse(
            '<?php return ["A" => unsupported(), ["A" => "first", "B" => "second"], "A" => "later"];',
        ) ?? [];
        $path = new ClassmapPath();
        $ordinary = (new ClassmapEntries($path, [], null))->collect($ast);
        self::assertSame(['A' => 'first', 'B' => 'second'], $ordinary);
        $cold = self::budget(10);
        self::assertSame($ordinary, (new ClassmapEntries($path, [], $cold))->collect($ast));
    }

    #[Test]
    #[TestWith(['class A {} class B {} class Last {} class Ignored {}', '\\\\lAST', 5, 20])]
    #[TestWith(['class A {} if ($ok) { class Last {} } class B {}', 'LAST', 6, 15])]
    #[TestWith(['new class {}; class A {} class BB {}', 'None', 6, 14])]
    #[TestWith(['namespace N; class A {} class BB {}', '\\n\\bb', 4, 20])]
    public function itChargesTheRequestOnceAndEachVisitedNamedDeclaration(string $body, string $request, int $entries, int $bytes): void
    {
        $this->assertExactWork('<?php ' . $body, $request, $entries, $bytes);
    }

    #[Test]
    public function itFoldsALongRequestOnceAcrossBothSearches(): void
    {
        $source = '<?php ';
        $bytes = 0;
        for ($i = 0; $i < 2000; ++$i) {
            $name = 'T' . $i;
            $source .= 'class ' . $name . ' {} ';
            $bytes += \strlen($name);
        }
        $request = str_repeat('Z', 65536);
        $this->assertExactWork($source, $request, 4002, 2 * (\strlen($request) + $bytes));
    }

    #[Test]
    #[TestWith(['class C extends %1$s {}', 1, 0])]
    #[TestWith(['class C implements %1$s, %1$s {}', 2, 1])]
    #[TestWith(['interface C extends %1$s, %1$s {}', 2, 1])]
    #[TestWith(['class C { use %1$s, %1$s; }', 2, 1])]
    public function itChargesEachOriginalAliasBeforeResolvingShortRelations(string $pattern, int $uses, int $lists): void
    {
        $alias = str_repeat('A', 10000);
        $source = '<?php use V\R as ' . $alias . '; ' . \sprintf($pattern, $alias);
        // Request trim and fold, candidate fold and retained declaration spelling.
        $this->assertExactWork($source, 'C', 3 + 2 * $uses + $lists, 4 + $uses * (\strlen($alias) + \strlen('V\R')));
    }

    private function assertExactWork(string $source, string $request, int $entries, int $bytes): void
    {
        $parser = new DeclaredSupertypeParser(null);
        $ordinary = $parser->parse($source, $request);
        self::assertNotSame('the mapped source file could not be parsed', $ordinary->unreadable);
        foreach ([[$entries - 1, $bytes], [$entries, $bytes - 1]] as [$e, $b]) {
            $budget = new InstallBudget(new InstallLimits($e, $b, 100000));
            try {
                $parser->parse($source, $request, $budget);
                self::fail('A short name allowance must refuse the additional read.');
            } catch (DeclarationObservationUnavailable) {
                self::assertTrue($budget->limitExceeded);
            }
        }
        $exact = new InstallBudget(new InstallLimits($entries, $bytes, 100000));
        self::assertEquals($ordinary, $parser->parse($source, $request, $exact));
        self::assertTrue($exact->valid);
    }

    #[Test]
    #[TestWith(['class Example implements %s {}'])]
    #[TestWith(['interface Example extends %s {}'])]
    #[TestWith(['class Example { use %s; }'])]
    public function itChargesRepeatedRelationshipOccurrencesBeforeDeduplication(string $pattern): void
    {
        $parser = new DeclaredSupertypeParser(null);
        $source = '<?php namespace Lib; use Vendor\Related as R; ' . \sprintf($pattern, str_repeat('R,', 256) . 'R');
        $ordinary = $parser->parse($source, 'Lib\Example');
        self::assertSame(['Vendor\Related'], [...$ordinary->interfaces, ...$ordinary->traits]);
        $budget = self::budget(10);
        try {
            $parser->parse($source, 'Lib\Example', $budget);
            self::fail('Repeated names must cost work even when only one survives.');
        } catch (DeclarationObservationUnavailable) {
            self::assertTrue($budget->limitExceeded);
        }
        self::assertEquals($ordinary, $parser->parse($source, 'Lib\Example'));
        // Three identity operations, two representations per occurrence and one surviving key.
        self::assertEquals($ordinary, $parser->parse($source, 'Lib\Example', self::budget(3 + 2 * 257 + 1)));
    }

    #[Test]
    public function itReadsMethodsAndAliasesWithManyCallsToAHoistedFunctionUnderASmallEntryLimit(): void
    {
        $source = '<?php namespace Lib; use Vendor\Base as ParentType; '
            . 'class Example extends ParentType implements A { use T { render as __toString; } '
            . 'public function __toString() { ' . str_repeat('later();', 2048) . ' return ""; } } function later() {}';
        $parser = new DeclaredSupertypeParser(null);
        $answer = $parser->parse($source, 'Lib\Example', self::budget(5 + 3 + 3));
        self::assertSame('Vendor\Base', $answer->parent);
        self::assertSame(['Lib\A'], $answer->interfaces);
        self::assertSame(['Lib\T'], $answer->traits);
        self::assertTrue($answer->declaresToString);
        self::assertTrue($answer->aliasesTraitMethodAsToString);
        self::assertEquals($parser->parse($source, 'Lib\Example'), $answer);
    }

    #[Test]
    #[TestWith(['if ($ok) { class Example {} }', 'the mapped declaration is conditional', 3])]
    #[TestWith(['class Other {}', 'the mapped source file does not declare the requested PHP identity', 4])]
    #[TestWith(['class Example {', 'the mapped source file could not be parsed', 1])]
    #[TestWith(['use A as X; use B as X; class Example {}', 'the mapped source file could not be parsed', 1])]
    public function itKeepsOrdinaryRefusalReasons(string $body, string $reason, int $entries): void
    {
        $parser = new DeclaredSupertypeParser(null);
        $source = '<?php namespace Lib; ' . $body;
        $answer = $parser->parse($source, 'Lib\Example', self::budget($entries));
        self::assertSame($reason, $answer->unreadable);
        self::assertEquals($parser->parse($source, 'Lib\Example'), $answer);
    }

    private static function budget(int $entries): InstallBudget
    {
        return new InstallBudget(new InstallLimits($entries, 1000000, 100000));
    }
}
