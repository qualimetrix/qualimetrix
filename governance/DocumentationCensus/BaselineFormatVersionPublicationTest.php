<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\DocumentationCensus;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineFormatVersion;

/**
 * A version bump can leave the baseline's published instructions on an older
 * format. Product regressions cannot reach those independent claims.
 *
 * These declarations cover the current baseline contract and migration
 * guidance in the architecture and bilingual usage pages. New publication
 * locations must be declared here; unrelated prose and numbers outside these
 * declarations are deliberately outside the control.
 */
final class BaselineFormatVersionPublicationTest extends TestCase
{
    /** @var list<array{path: string, pattern: string, oldest?: true}> */
    private const array PUBLICATIONS = [
        ['path' => 'docs/ARCHITECTURE.md', 'pattern' => '~versioned v(\d+) root baseline~'],
        ['path' => 'docs/ARCHITECTURE.md', 'pattern' => '~The version (\d+) baseline compares~'],
        ['path' => 'website/docs/usage/baseline.md', 'pattern' => '~A version (\d+) baseline records~'],
        ['path' => 'website/docs/usage/baseline.md', 'pattern' => '~v(\d+) is current and v\d+ still loads~'],
        ['path' => 'website/docs/usage/baseline.md', 'pattern' => '~version to (\d+) and explicitly add~', 'oldest' => true],
        ['path' => 'website/docs/usage/baseline.ru.md', 'pattern' => '~Baseline версии (\d+) хранит~u'],
        ['path' => 'website/docs/usage/baseline.ru.md', 'pattern' => '~Текущая версия v(\d+), v\d+ тоже загружается~u'],
        ['path' => 'website/docs/usage/baseline.ru.md', 'pattern' => '~на (\d+) и явно добавь~u', 'oldest' => true],
    ];

    #[Test]
    public function itBindsEveryCurrentVersionStatementToItsPublication(): void
    {
        $root = \dirname(__DIR__, 2);
        $content = [];
        foreach (self::PUBLICATIONS as ['path' => $path]) {
            if (!isset($content[$path])) {
                $bytes = file_get_contents($root . '/' . $path);
                self::assertIsString($bytes, 'Cannot read baseline publication: ' . $path);
                $content[$path] = $bytes;
            }
        }
        $problems = [];
        foreach (self::PUBLICATIONS as $publication) {
            ['path' => $path, 'pattern' => $pattern] = $publication;
            $expected = isset($publication['oldest']) ? BaselineFormatVersion::OLDEST_READABLE : BaselineFormatVersion::CURRENT;
            $bytes = $content[$path] ?? '';
            $count = preg_match_all($pattern, $bytes, $matches, \PREG_OFFSET_CAPTURE);
            if ($count !== 1) {
                $problems[] = $path . ': stale or ambiguous publication: ' . $pattern;
                continue;
            }
            $version = $matches[1][0][0];
            if ((int) $version !== $expected) {
                $problems[] = \sprintf('%s: publication states %s; expected %d.', $path, $version, $expected);
            }
        }
        self::assertSame([], $problems, implode("\n", $problems));
    }
}
