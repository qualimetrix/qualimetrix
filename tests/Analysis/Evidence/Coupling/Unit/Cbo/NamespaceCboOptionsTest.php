<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\Cbo;

use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\NamespaceCboOptions;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;

#[CoversClass(NamespaceCboOptions::class)]
final class NamespaceCboOptionsTest extends TestCase
{
    #[Test]
    public function itRequiresAnExplicitNamespacePolicy(): void
    {
        $options = NamespaceCboOptions::fromResolved(ResolvedOptionsFixture::values(NamespaceCboOptions::class, []));

        self::assertFalse((new NamespaceCboOptions())->isEnabled());
        self::assertFalse($options->isEnabled());
        self::assertFalse($options->withOverride(1, 2)->isEnabled());
    }
}
