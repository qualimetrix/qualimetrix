<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Cohesion\Unit;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomMethodPopulation;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomVisitor;
use Qualimetrix\Analysis\Evidence\Cohesion\OwnReference\OwnProperty;
use Qualimetrix\Analysis\Evidence\Cohesion\TccLccVisitor;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(OwnProperty::class)]
#[CoversClass(LcomVisitor::class)]
#[CoversClass(TccLccVisitor::class)]
final class OwnPropertyTest extends TestCase
{
    private const array READS = ['id' => true, 'Text' => true, '' => true, '0' => true];

    #[Test]
    public function itKeepsLiteralReadsAndOnlyDefersDynamicReadsOfTheCurrentObjectInLcom(): void
    {
        $visitor = new LcomVisitor();
        self::collect($visitor);
        $facts = array_values($visitor->getClassData())[0]->factState();
        self::assertSame(['read' => self::READS], $facts['propertyAccesses']);
        self::assertSame(['later' => self::READS + [LcomMethodPopulation::ANY_PROPERTY => true]], $facts['deferredPropertyAccesses']);
    }

    #[Test]
    public function itKeepsOnlyLiteralReadsOfTheCurrentObjectInTcc(): void
    {
        $visitor = new TccLccVisitor();
        self::collect($visitor);
        $facts = array_values($visitor->getClassData())[0]->factState();
        self::assertSame(['read' => self::READS, 'later' => self::READS], $facts['propertyAccesses']);
    }

    private static function collect(LcomVisitor|TccLccVisitor $visitor): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse(<<<'PHP'
            <?php
            class Example {
                public function read($name, $other) {
                    return [$this->id, $this?->{'Text'}, $this->{''}, $this?->{'0'}, $this->$name, $other->foreign];
                }
                public function later($name) {
                    return fn() => [$this?->id, $this->{'Text'}, $this?->{''}, $this->{'0'}, $this?->$name];
                }
                public function foreign($other, $name) {
                    return fn() => [$other?->foreign, $other->$name];
                }
            }
            PHP) ?? [];
        NameResolution::resolve($ast);
        (new NodeTraverser($visitor))->traverse($ast);
    }
}
