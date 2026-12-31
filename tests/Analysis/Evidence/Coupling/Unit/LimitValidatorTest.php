<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboLimitValidator;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboRule;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentLimitValidator;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentRule;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitValidator;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Core\Symbol\SymbolLevel;

#[CoversClass(LimitValidator::class)]
final class LimitValidatorTest extends TestCase
{
    #[Test]
    public function itKeepsTheProducerAndOrderedProjectGatesOnEachAudit(): void
    {
        foreach ([
            [CboRule::class, new CboLimitValidator(new CboOptions())],
            [EfferentRule::class, new EfferentLimitValidator(new EfferentOptions())],
        ] as [$rule, $validator]) {
            self::assertSame($rule::NAME, $validator::producerRuleName());
            self::assertSame($rule::SHAPE, $validator::shape());
            $declarations = $validator::channelDeclarations();
            self::assertSame([$rule::UNMATCHED], array_keys($declarations));
            $gates = $declarations[$rule::UNMATCHED]->gatesFor(new FindingChannel($rule::UNMATCHED), SymbolLevel::Project);
            self::assertSame(['scope', 'removed-code'], array_column($gates, 'id'));
            self::assertSame(['namespaceLimitReachable', 'namespaceLimitObserved'], array_column(array_column($gates, 'predicate'), 'source'));
        }
    }

    #[Test]
    public function itRefusesOptionsFromTheOtherProducerEvenWhenBothAreInactive(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('validator for "coupling.cbo" received options for "coupling.ce"');
        new CboLimitValidator(new EfferentOptions());
    }
}
