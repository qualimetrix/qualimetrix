<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\ConfigSchema;

#[CoversClass(ConfigSchema::class)]
final class ConfigSchemaTest extends TestCase
{
    #[Test]
    public function itListsAllExpectedRootKeys(): void
    {
        $keys = ConfigSchema::allowedRootKeys();

        // Top-level direct keys
        self::assertContains('paths', $keys);
        self::assertContains('exclude', $keys);
        self::assertContains('format', $keys);
        self::assertContains('rules', $keys);
        self::assertContains('failOn', $keys);

        // Section keys (derived from dotted entries)
        self::assertContains('cache', $keys);
        self::assertNotContains('namespace', $keys);
        self::assertNotContains('aggregation', $keys);
        self::assertContains('coupling', $keys);
        self::assertContains('parallel', $keys);

        // Owner document roots retain their canonical spelling; legacy leaves are camelCase.
        self::assertContains('computed_metrics', $keys);
        self::assertContains('memoryLimit', $keys);
        self::assertContains('exclude_health', $keys);
        self::assertContains('includeGenerated', $keys);
        self::assertContains(ConfigSchema::COUPLING, ConfigSchema::DOCUMENT_ROOTS);
    }
}
