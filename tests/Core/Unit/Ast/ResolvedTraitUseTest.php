<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Ast;

use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Ast\ResolvedTraitUse;

#[CoversClass(ResolvedTraitUse::class)]
final class ResolvedTraitUseTest extends TestCase
{
    #[Test]
    public function itResolvesNamesAndKeepsInterleavedAdaptationsInSourceOrder(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse(<<<'PHP'
            <?php
            namespace App;
            use Vendor\First as A;
            class Consumer {
                use A, B, \C {
                    B::doWork as private backup;
                    A::doWork insteadof B, \C;
                    helper as protected;
                    A::run as RunAgain;
                }
            }
            PHP) ?? [];
        NameResolution::resolve($ast);
        $use = (new NodeFinder())->findFirstInstanceOf($ast, TraitUse::class);
        self::assertInstanceOf(TraitUse::class, $use);
        self::assertSame(['Vendor\First', 'App\B', 'C'], ResolvedTraitUse::traits($use));
        self::assertSame([
            ['trait' => 'App\B', 'method' => 'doWork', 'alias' => 'backup', 'visibility' => 'private'],
            ['trait' => 'Vendor\First', 'method' => 'doWork', 'insteadOf' => ['App\B', 'C']],
            ['trait' => null, 'method' => 'helper', 'alias' => null, 'visibility' => 'protected'],
            ['trait' => 'Vendor\First', 'method' => 'run', 'alias' => 'RunAgain', 'visibility' => null],
        ], iterator_to_array(ResolvedTraitUse::adaptations($use)));
    }
}
