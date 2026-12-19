<?php

declare(strict_types=1);

namespace App\Tests;

use App\Commerce\PreviewFilter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PreviewFilterTest extends TestCase
{
    #[Test]
    public function itCreatesAPreview(): void
    {
        self::assertIsObject(new PreviewFilter());
    }
}
