<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\Efferent;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\ClassEfferentOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentOptions;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\NamespaceEfferentOptions;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(EfferentOptions::class)]
#[CoversClass(ClassEfferentOptions::class)]
#[CoversClass(NamespaceEfferentOptions::class)]
final class EfferentOptionsTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, bool, bool}> */
    public static function provideSwitches(): iterable
    {
        yield 'nothing written' => [[], false, false];
        yield 'an empty level' => [['class' => [], 'namespace' => ['warning' => null]], false, false];
        yield 'the rule on' => [['enabled' => true], true, true];
        yield 'the rule on beside one limit' => [['enabled' => true, 'class' => ['warning' => 10]], true, true];
        yield 'the rule on beside a level switched off' => [['enabled' => true, 'namespace' => ['enabled' => false]], true, false];
        yield 'the rule off beside limits' => [['enabled' => false, 'class' => ['error' => 30], 'namespace' => ['enabled' => true]], false, false];
        yield 'a class limit' => [['class' => ['warning' => 10]], true, false];
        yield 'a class pass/fail limit' => [['class' => ['threshold' => 10]], true, false];
        yield 'a namespace limit' => [['namespace' => ['error' => 90]], false, true];
        yield 'a class switch' => [['class' => ['enabled' => true]], true, false];
        yield 'a limit under a level switched off' => [['class' => ['enabled' => false, 'error' => 30]], false, false];
    }

    /** @param array<string, mixed> $values */
    #[Test]
    #[DataProvider('provideSwitches')]
    public function itSwitchesALevelOnForALimitOrASwitchAndNeverOffForALimit(array $values, bool $class, bool $namespace): void
    {
        $options = EfferentOptions::fromResolved(ResolvedOptionsFixture::values(EfferentOptions::class, $values));

        self::assertSame($class, $options->class->isEnabled());
        self::assertSame($namespace, $options->namespace->isEnabled());
        self::assertSame($class || $namespace, $options->isEnabled());
    }

    #[Test]
    public function itFillsAnUnwrittenEdgeWithTheDefaultOfItsLevel(): void
    {
        $options = EfferentOptions::fromResolved(ResolvedOptionsFixture::values(
            EfferentOptions::class,
            ['class' => ['warning' => 5], 'namespace' => ['error' => 80]],
        ));

        self::assertSame([5, 20], [$options->class->warning, $options->class->error]);
        self::assertSame([40, 80], [$options->namespace->warning, $options->namespace->error]);
        $band = $options->namespace->decisionBand();
        self::assertSame('default', $band->sources['warning']);
        self::assertInstanceOf(\Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin::class, $band->sources['error']);
        $changed = $options->namespace->withOverride(20, null)->decisionBand();
        self::assertSame('override', $changed->sources['warning']);
        self::assertSame($band->sources['error'], $changed->sources['error']);
    }

    #[Test]
    public function itReachesABoundaryAtItsExactValue(): void
    {
        $class = new ClassEfferentOptions(enabled: true);
        self::assertSame(
            [null, Severity::Warning, Severity::Warning, Severity::Error],
            array_map($class->getSeverity(...), [13, 14, 19, 20]),
        );

        $namespace = new NamespaceEfferentOptions(enabled: true);
        self::assertSame(
            [null, Severity::Warning, Severity::Warning, Severity::Error],
            array_map($namespace->getSeverity(...), [39, 40, 59, 60]),
        );
    }

    #[Test]
    public function itKeepsTheSwitchWhenALimitIsOverridden(): void
    {
        self::assertEquals(new ClassEfferentOptions(true, 6, 20), (new ClassEfferentOptions(true))->withOverride(6, null));
        $changed = (new NamespaceEfferentOptions())->withOverride(null, 7);
        self::assertSame([false, 40, 7, 'override'], [$changed->enabled, $changed->warning, $changed->error, $changed->limits->sources->error]);
    }
}
