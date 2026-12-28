<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\TestSuiteHygiene;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TestArtifactsHaveOwnersTest extends TestCase
{
    // The global JSON ignore rule can hide these inputs before staging.
    private const REQUIRED_FIXTURES = [
        'tests/Analysis/Policy/Architecture/Fixtures/Sample/expected-violations.json',
        'tests/Analysis/Policy/Architecture/Fixtures/Sample/phase1-compat-violations-warn.json',
        'tests/Analysis/Policy/Architecture/Fixtures/Sample/phase1-compat-violations.json',
    ];

    private const SYSTEM_SUPPORT = [
        'tests/bootstrap.php' => 'TestSupport/WorkingDirectory',
        'tests/TestSupport/WorkingDirectory/SuiteWorkingDirectoryExtension.php' => 'TestSupport/WorkingDirectory',
        'tests/TestSupport/WorkingDirectory/RunsFromRepositoryRoot.php' => 'TestSupport/WorkingDirectory',
        'tests/TestSupport/WorkingDirectory/declared-residue.tsv' => 'TestSupport/WorkingDirectory',
        'tests/TestSupport/Logging/Support/RecordingLogger.php' => 'TestSupport/Logging',
    ];

    #[Test]
    public function itRecognizesEveryArtifactOutsidePhpunitDiscovery(): void
    {
        $owners = TestSubjectPaths::ownerPaths();
        $directories = [];
        foreach (self::REQUIRED_FIXTURES as $path) {
            self::assertTrue(is_file(TestTree::absolute($path)), 'Missing fixture: ' . $path);
        }
        foreach (array_unique([...TestTree::artifacts(), ...self::REQUIRED_FIXTURES]) as $path) {
            $owner = self::owner($path, $owners);
            $kind = self::kind($path);
            if (isset(self::SYSTEM_SUPPORT[$path])) {
                self::assertSame('support', $kind, $path);
            }
            if ($kind !== 'fixture') {
                continue;
            }
            for ($dir = \dirname($path); preg_match('~/Fixture|/data~', $dir) === 1; $dir = \dirname($dir)) {
                $directories[$dir][$owner] = true;
            }
        }
        self::assertNotEmpty($directories, 'No fixture directories found.');
    }

    #[Test]
    public function itRejectsAnUnownedPlaceholderEvenWhenItsKindIsKnown(): void
    {
        $path = 'tests/Probe/.gitkeep';
        self::assertSame('placeholder', self::kind($path));
        $owners = TestSubjectPaths::ownerPaths();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unowned test artifact: ' . $path);
        self::owner($path, $owners);
    }

    #[Test]
    public function itKeepsSystemSupportInItsOwnSubjects(): void
    {
        $children = glob(TestTree::absolute('tests/TestSupport/*'));
        self::assertNotFalse($children);
        foreach ($children as $child) {
            self::assertFalse(is_file($child), 'Direct file under TestSupport: ' . $child);
        }
        foreach (self::SYSTEM_SUPPORT as $path => $owner) {
            self::assertTrue(is_file(TestTree::absolute($path)), 'Missing ' . $owner . ' file: ' . $path);
        }
    }

    /** @param array<string, string> $owners */
    private static function owner(string $path, array $owners): string
    {
        foreach (ToolingTestRoots::OWNERS as $root => $owner) {
            if (str_ends_with($root, '/') ? str_starts_with($path, $root) : $path === $root) {
                return $owner;
            }
        }
        if (isset(self::SYSTEM_SUPPORT[$path])) {
            return self::SYSTEM_SUPPORT[$path];
        }
        if (str_starts_with($path, 'scripts/tests/') && isset($owners['Analysis/Evidence/Measurement'])) {
            return 'Analysis/Evidence/Measurement';
        }

        // Walk segment boundaries so nested owners win independently of map order.
        $directory = \dirname($path);
        while (str_starts_with($directory, 'tests/')) {
            $subject = substr($directory, 6);
            if (isset($owners[$subject])) {
                // These subjects have no general fixture or support allowance.
                if (\in_array($subject, ['Analysis/ProjectManifest', 'Analysis/Snapshot', 'Infrastructure/Composer', 'Infrastructure/Git'], true)
                    || ($subject === 'Analysis/Evidence/Prioritization' && $path !== 'tests/Analysis/Evidence/Prioritization/Support/StubRemediationMinutes.php')
                ) {
                    break;
                }

                return $subject;
            }
            $directory = \dirname($directory);
        }

        throw new LogicException('Unowned test artifact: ' . $path);
    }

    private static function kind(string $path): string
    {
        return match (true) {
            preg_match('~/(?:Fixtures?|fixtures|data)/|Fixtures?\.php$~', $path) === 1,
            $path === 'tests/Infrastructure/Cache/Unit/ast-entry-classes.txt',
            $path === 'tests/Infrastructure/Cache/Unit/ast-entry-producer.json' => 'fixture',
            $path === 'tests/TestSupport/WorkingDirectory/declared-residue.tsv',
            str_contains($path, '/Support/'), str_ends_with($path, '.php') => 'support',
            $path === 'governance/PublishedText/README.md' => 'documentation',
            str_ends_with($path, 'package.json'), str_ends_with($path, 'vite.config.js') => 'non-php-test-config',
            str_ends_with($path, '.py'), str_ends_with($path, '.js') => 'non-php-test-process',
            str_ends_with($path, '.gitkeep') => 'placeholder',
            default => throw new LogicException('Unknown test artifact kind: ' . $path),
        };
    }
}
