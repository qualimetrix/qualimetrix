<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\DistributedPackage;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Governance\TestSuiteHygiene\ToolingTestRoots;

require_once \dirname(__DIR__) . '/TestSuiteHygiene/ToolingTestRoots.php';

final class DockerBuildContextExcludesToolingTestRootsTest extends TestCase
{
    /** @var array<string, string> Directory => covering pattern and justification. */
    private const array EXCUSED_KEYS = [];

    #[Test]
    public function itExcludesEveryDirectoryShapedToolingTestRootFromTheDockerBuildContext(): void
    {
        $keys = array_filter(
            array_keys(ToolingTestRoots::OWNERS),
            static fn(string $key): bool => str_ends_with($key, '/'),
        );
        self::assertNotSame([], $keys);
        self::assertSame([], array_diff(array_keys(self::EXCUSED_KEYS), $keys), 'Stale Docker exclusions');

        // Require an explicit literal exclusion. A later literal negation undoes it;
        // broader globs are outside this check, including negated globs.
        $lastMatch = [];
        $lines = file(\dirname(__DIR__, 2) . '/.dockerignore', \FILE_IGNORE_NEW_LINES);
        self::assertNotFalse($lines);
        foreach ($lines as $line) {
            $pattern = trim($line);
            $negated = str_starts_with($pattern, '!');
            $lastMatch[$negated ? substr($pattern, 1) : $pattern] = !$negated;
        }

        foreach (array_diff($keys, array_keys(self::EXCUSED_KEYS)) as $key) {
            self::assertTrue($lastMatch[$key] ?? false, '.dockerignore needs a final literal exclusion for ' . $key);
        }
    }
}
