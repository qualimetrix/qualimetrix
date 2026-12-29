<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\TestSuiteHygiene;

use DOMDocument;
use DOMElement;
use DOMXPath;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 2) . '/scripts/subprocess/ChildProcess.php';
require_once __DIR__ . '/ToolingTestRoots.php';
require_once __DIR__ . '/TestTree.php';
require_once __DIR__ . '/TestSubjectPaths.php';

final class RegisteredDirectoriesReachTrackedFilesTest extends TestCase
{
    /** @var array<string, string> Exact directory with trailing slash => reason it belongs outside the scan. */
    private const array NON_SCANNED_TEST_DIRECTORIES = [];

    #[Test]
    public function itFindsATrackedFileUnderEverySuiteDirectory(): void
    {
        // An empty directory can survive a move locally but disappear on a fresh
        // clone, where one missing directory stops PHPUnit before any test runs.
        $registered = self::registeredDirectories();
        $tracked = self::gitFiles(['--cached']);
        self::assertGreaterThan(50, \count($registered));
        self::assertGreaterThan(500, \count($tracked));
        $expected = self::requiredSuites($tracked, TestTree::testFiles());
        self::assertSame($expected, $registered, 'Register each tracked test root exactly once in phpunit.xml.dist.');
    }

    #[Test]
    public function itIncludesNewTestsAndEveryTestDirectoryReportedByGit(): void
    {
        $registered = self::registeredDirectories();
        $paths = self::gitFiles(['--cached', '--others', '--exclude-standard']);
        $required = self::requiredSuites($paths, TestTree::testFiles());
        self::assertSame([], array_diff_assoc($required, $registered), 'Missing or misplaced PHPUnit directories.');

        $directories = [];
        foreach ($paths as $path) {
            // Only the search for additional roots skips dependency trees.
            if (!self::isProjectFile($path)) {
                continue;
            }
            // Only the shallowest test-shaped parent matters: it covers nested fixtures.
            $prefix = '';
            foreach (explode('/', \dirname($path)) as $segment) {
                $prefix .= $segment . '/';
                if (\in_array($segment, ['tests', 'test', 'Tests', '__tests__', 'spec'], true)) {
                    $directories[$prefix] = true;

                    break;
                }
            }
        }

        self::assertNotSame([], $directories);
        self::assertSame([], self::unregisteredDirectories(array_keys($directories), self::NON_SCANNED_TEST_DIRECTORIES));
    }

    #[Test]
    public function itChecksToolingRegistrationsAgainstTheFilesystem(): void
    {
        // The glob also sees empty and ignored roots, which git cannot report.
        $onDisk = [];
        foreach (['scripts', 'tools'] as $parent) {
            $roots = glob(TestTree::absolute($parent . '/*/tests'), \GLOB_ONLYDIR);
            self::assertNotFalse($roots);
            foreach ($roots as $root) {
                $key = TestTree::relativePath($root) . '/';
                self::assertArrayHasKey($key, ToolingTestRoots::OWNERS);
                $onDisk[$key] = true;
            }
        }
        foreach (array_keys(ToolingTestRoots::OWNERS) as $key) {
            if (preg_match('#^(scripts|tools)/[^/]+/tests/$#', $key) === 1) {
                self::assertArrayHasKey($key, $onDisk);
            } elseif (str_ends_with($key, '/')) {
                self::assertDirectoryExists(TestTree::absolute($key));
            } else {
                self::assertTrue(is_file(TestTree::absolute($key)), $key);
            }
        }
    }

    #[Test]
    public function itRefusesUnregisteredRootsAndExemptionsWithoutALiveReason(): void
    {
        self::assertSame([
            'probe-tool/tests/' => 'Unregistered test directory',
            'fixtures/gone/tests/' => 'Stale exemption',
            'tests/' => 'Empty exemption reason',
            'html-report/tests/' => 'Already scanned',
        ], self::unregisteredDirectories(
            ['probe-tool/tests/', 'tests/', 'html-report/tests/', 'fixtures/example/tests/'],
            [
                'fixtures/gone/tests/' => 'Removed example',
                'tests/' => '   ',
                'html-report/tests/' => 'Viewer',
                'fixtures/example/tests/' => 'Example project',
            ],
        ));
    }

    #[Test]
    public function itRequiresAnExactRegistrationForANewProductTestLevel(): void
    {
        $product = 'tests/Reporting/GraphProjection/Functional/GuardProbeTest.php';
        $nested = 'scripts/cross-tool-comparison/tests/Fixtures/vendor/ProbeTest.php';
        self::assertSame([
            'scripts/cross-tool-comparison/tests' => 'Tooling',
            'tests/Reporting/GraphProjection/Functional' => 'Functional',
        ], self::requiredSuites(
            [$product, $nested, 'src/Analysis/Policy/Architecture/Expectation/PolicyTest.php'],
            [$product, $nested],
        ));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('tests/Core/Unit/Integration/GuardProbeTest.php');
        self::expectedRegistration('tests/Core/Unit/Integration/GuardProbeTest.php');
    }

    #[Test]
    public function itRequiresToolingTestsToReachTheIndependentDiscoveryCheck(): void
    {
        $path = 'scripts/cross-tool-comparison/tests/ProbeTest.php';
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($path . ' is outside the PSR-4 development roots');
        self::requiredSuites([$path], []);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $corpus Files checked against the live PHPUnit listing.
     *
     * @return array<string, string>
     */
    private static function requiredSuites(array $paths, array $corpus): array
    {
        $checked = array_fill_keys($corpus, true);
        $expected = [];
        foreach ($paths as $path) {
            if (self::isTestFile($path)) {
                if (!isset($checked[$path])) {
                    throw new LogicException($path . ' is outside the PSR-4 development roots or missing from disk.');
                }
                [$directory, $suite] = self::expectedRegistration($path);
                $expected[$directory] = $suite;
            }
        }
        ksort($expected);

        return $expected;
    }

    /**
     * @param list<string> $directories
     * @param array<string, string> $exceptions
     *
     * @return array<string, string>
     */
    private static function unregisteredDirectories(array $directories, array $exceptions): array
    {
        $unclaimed = [];
        foreach ($directories as $directory) {
            foreach (ToolingTestRoots::directories() as $root) {
                if (str_starts_with($directory, $root)) {
                    continue 2;
                }
            }
            $unclaimed[$directory] = 'Unregistered test directory';
        }

        $errors = array_diff_key($unclaimed, $exceptions);
        foreach ($exceptions as $directory => $reason) {
            if (trim($reason) === '') {
                $errors[$directory] = 'Empty exemption reason';
            } elseif (!\in_array($directory, $directories, true)) {
                $errors[$directory] = 'Stale exemption';
            } elseif (!isset($unclaimed[$directory])) {
                $errors[$directory] = 'Already scanned';
            }
        }

        return $errors;
    }

    private static function isProjectFile(string $path): bool
    {
        return array_intersect(explode('/', \dirname($path)), ['vendor', 'node_modules']) === [];
    }

    private static function isTestFile(string $path): bool
    {
        if (!str_ends_with($path, 'Test.php')) {
            return false;
        }
        foreach (ToolingTestRoots::directories() as $root) {
            if (str_starts_with($path, $root)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{string, string} Directory and suite required by the test layout. */
    private static function expectedRegistration(string $path): array
    {
        $segments = explode('/', \dirname($path));
        if ($segments[0] === 'governance' && isset($segments[1])) {
            return ['governance/' . $segments[1], 'Governance'];
        }
        if ($segments[0] === 'tests') {
            $levels = array_intersect($segments, TestSubjectPaths::LEVELS);
            if (\count($levels) !== 1 || !isset($segments[2])) {
                throw new LogicException($path . ' must name one test level after its owner.');
            }
            $index = array_key_first($levels);
            if ($index < 2) {
                throw new LogicException($path . ' lacks an owner.');
            }
            $directory = implode('/', \array_slice($segments, 0, $index + 1));
            if ($segments[1] === 'Infrastructure' && $directory !== 'tests/Infrastructure/Console/Functional') {
                return ['tests/Infrastructure', 'Infrastructure'];
            }

            return [$directory, $segments[$index]];
        }
        foreach (array_keys(ToolingTestRoots::OWNERS) as $root) {
            if (str_ends_with($root, '/') && str_starts_with($path, $root)) {
                return [rtrim($root, '/'), 'Tooling'];
            }
        }

        throw new LogicException('No test root for ' . $path);
    }

    /** @return array<string, string> Directory => suite. */
    private static function registeredDirectories(): array
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML(TestTree::read('phpunit.xml.dist')));
        $nodes = (new DOMXPath($document))->query('/phpunit/testsuites/testsuite/directory');
        self::assertNotFalse($nodes);
        $directories = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $suite = $node->parentNode;
            self::assertInstanceOf(DOMElement::class, $suite);
            $directory = rtrim(trim($node->textContent), '/');
            self::assertArrayNotHasKey($directory, $directories, 'Duplicate registration: ' . $directory);
            $directories[$directory] = $suite->getAttribute('name');
        }
        ksort($directories);

        return $directories;
    }

    /**
     * @param list<string> $options
     *
     * @return list<string>
     */
    private static function gitFiles(array $options): array
    {
        $result = ChildProcess::run(['git', 'ls-files', '-z', ...$options], TestTree::projectRoot());
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertStringEndsWith("\0", $result['stdout']);

        return explode("\0", substr($result['stdout'], 0, -1));
    }
}
