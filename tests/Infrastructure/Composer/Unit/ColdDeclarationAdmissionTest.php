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
        self::assertEquals($ordinary, $parser->parse($source, 'Lib\Example', self::budget(258)));
    }

    #[Test]
    public function itReadsMethodsAndAliasesWithManyCallsToAHoistedFunctionUnderASmallEntryLimit(): void
    {
        $source = '<?php namespace Lib; use Vendor\Base as ParentType; '
            . 'class Example extends ParentType implements A { use T { render as __toString; } '
            . 'public function __toString() { ' . str_repeat('later();', 2048) . ' return ""; } } function later() {}';
        $parser = new DeclaredSupertypeParser(null);
        $answer = $parser->parse($source, 'Lib\Example', self::budget(5));
        self::assertSame('Vendor\Base', $answer->parent);
        self::assertSame(['Lib\A'], $answer->interfaces);
        self::assertSame(['Lib\T'], $answer->traits);
        self::assertTrue($answer->declaresToString);
        self::assertTrue($answer->aliasesTraitMethodAsToString);
        self::assertEquals($parser->parse($source, 'Lib\Example'), $answer);
    }

    #[Test]
    #[TestWith(['if ($ok) { class Example {} }', 'the mapped declaration is conditional'])]
    #[TestWith(['class Other {}', 'the mapped source file does not declare the requested PHP identity'])]
    #[TestWith(['class Example {', 'the mapped source file could not be parsed'])]
    #[TestWith(['use A as X; use B as X; class Example {}', 'the mapped source file could not be parsed'])]
    public function itKeepsOrdinaryRefusalReasons(string $body, string $reason): void
    {
        $parser = new DeclaredSupertypeParser(null);
        $source = '<?php namespace Lib; ' . $body;
        $answer = $parser->parse($source, 'Lib\Example', self::budget(1));
        self::assertSame($reason, $answer->unreadable);
        self::assertEquals($parser->parse($source, 'Lib\Example'), $answer);
    }

    private static function budget(int $entries): InstallBudget
    {
        return new InstallBudget(new InstallLimits($entries, 1000000, 100000));
    }
}
