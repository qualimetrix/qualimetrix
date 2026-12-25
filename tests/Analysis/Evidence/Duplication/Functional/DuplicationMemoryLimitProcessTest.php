<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Duplication\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

final class DuplicationMemoryLimitProcessTest extends TestCase
{
    private const string MEMORY_LIMIT = '24M';
    private const int MEBIBYTE = 1024 * 1024;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/qmx-duplication-memory-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/src', 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tmpDir);
    }

    #[Test]
    public function itBuildsTheExactCandidateIndexWithinABoundedMemoryLimit(): void
    {
        $this->createCorpus();
        $probePath = $this->createHashIndexProbe();
        $projectRoot = $this->projectRoot();

        [$exitCode, $stdout, $stderr] = $this->runProcess([
            \PHP_BINARY,
            '-d',
            'memory_limit=' . self::MEMORY_LIMIT,
            '-d',
            'xdebug.mode=off',
            $probePath,
            $projectRoot . '/vendor/autoload.php',
            $this->tmpDir . '/src',
        ]);

        self::assertSame(0, $exitCode, $stderr . "\n" . $stdout);

        /** @var array{candidateBuckets?: int, peakBytes?: int} $result */
        $result = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertGreaterThan(0, $result['candidateBuckets'] ?? 0, $stdout);
        self::assertLessThanOrEqual(24 * 1024 * 1024, $result['peakBytes'] ?? \PHP_INT_MAX, $stdout);
    }

    #[Test]
    public function itFindsADuplicateWithCompleteCoverageUnderTheMemoryLimit(): void
    {
        $this->createCorpus();
        $configPath = $this->tmpDir . '/qmx.yaml';
        file_put_contents($configPath, <<<'YAML'
onlyRules: ['duplication.clone']
failOn: none
rules:
  duplication.clone:
    min_tokens: 20
    min_lines: 3
YAML);

        [$exitCode, $stdout, $stderr] = $this->runQmx($configPath);

        self::assertSame(0, $exitCode, $stderr . "\n" . $stdout);

        /** @var array{coverage?: array{complete?: bool}, findings?: list<array{rule?: string}>} $report */
        $report = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($report['coverage']['complete'] ?? false, $stdout);
        self::assertContains(
            'duplication.clone',
            array_column($report['violations'] ?? [], 'rule'),
            $stdout,
        );
    }

    /**
     * 99 and 100 copies of one class exhausted a 128M limit while blocks
     * were kept per pair of copies, and 101 copies were skipped without a
     * trace; every one of these runs must now complete and report each copy.
     *
     * @return iterable<string, array{int}>
     */
    public static function provideCopyCountsAroundTheFormerBucketLimit(): iterable
    {
        yield '99 copies' => [99];
        yield '100 copies' => [100];
        yield '101 copies' => [101];
    }

    #[Test]
    #[DataProvider('provideCopyCountsAroundTheFormerBucketLimit')]
    public function itReportsEveryCopyOfABlockUnderTheDefaultMemoryLimit(int $copies): void
    {
        for ($copy = 0; $copy < $copies; $copy++) {
            file_put_contents($this->tmpDir . "/src/Copy{$copy}.php", $this->copiedClass("Copy{$copy}"));
        }
        $configPath = $this->tmpDir . '/qmx.yaml';
        file_put_contents($configPath, "onlyRules: ['duplication.clone']\nfailOn: none\n");

        [$exitCode, $stdout, $stderr] = $this->runQmx($configPath, '128M');

        self::assertSame(0, $exitCode, $stderr . "\n" . $stdout);

        /** @var array{coverage?: array{complete?: bool}, violations?: list<array{rule?: string, file?: string, message?: string}>} $report */
        $report = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($report['coverage']['complete'] ?? false, $stdout);
        $findings = $report['violations'] ?? [];
        self::assertCount($copies, $findings, $stdout);
        self::assertSame($copies, \count(array_unique(array_column($findings, 'file'))), 'one finding on each copy');

        foreach ($findings as $finding) {
            self::assertSame('duplication.clone', $finding['rule'] ?? null);
            self::assertStringContainsString("{$copies} occurrences", $finding['message'] ?? '');
        }
    }

    /**
     * Runs of one repeated statement, each of its own length, match one
     * another at every offset, and the matches stop agreeing at every run's
     * end. Twenty files of ten runs retain 364 blocks with 3 617 copies after
     * connected coverage and balanced segmentation, and 362 of the copies lie
     * in no longer one. Holding every match as
     * a block until the longer ones were known added 60 MiB to the peak of
     * the same command over a trivial project; the retained copies and their
     * JSON output add 14.
     */
    #[Test]
    public function itAddsBoundedMemoryForRunsOfARepeatedStatement(): void
    {
        $this->createRepeatedRuns(20);
        $configPath = $this->tmpDir . '/qmx.yaml';
        file_put_contents($configPath, "onlyRules: ['duplication.clone']\nfailOn: none\n");

        [$stdout, $addedPeak] = $this->runMeasuredAgainstATrivialProject($configPath, 'json');

        /** @var array{coverage?: array{complete?: bool}, violations?: list<array{rule?: string}>} $report */
        $report = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($report['coverage']['complete'] ?? false, $stdout);
        self::assertCount(362, $report['violations'] ?? []);
        self::assertLessThanOrEqual(32 * self::MEBIBYTE, $addedPeak);
    }

    #[Test]
    #[Group('benchmark')]
    public function itCompletesTheDuplicationLifetimePipelineWithinABoundedAddedPeak(): void
    {
        // The run adds 86 MiB. A lifetime-allocation regression is orders of
        // magnitude larger.
        $this->createRepeatedRuns(60);
        $configPath = $this->tmpDir . '/qmx.yaml';
        file_put_contents($configPath, "onlyRules: ['duplication.clone']\nfailOn: none\nrules:\n  duplication.clone:\n    min_tokens: 70\n    min_lines: 5\n    error: 50\n");
        [$stdout, $addedPeak] = $this->runMeasuredAgainstATrivialProject($configPath, 'summary');
        self::assertStringContainsString('Analysis complete: 60 analyzed, 0 generated file(s) excluded.', $stdout);
        self::assertStringNotContainsString('failed', strtolower($stdout));
        self::assertMatchesRegularExpression('/\b1122 violations \(/', $stdout);
        self::assertLessThanOrEqual(104 * self::MEBIBYTE, $addedPeak);
    }

    private function createRepeatedRuns(int $files): void
    {
        for ($file = 0; $file < $files; $file++) {
            $methods = [];
            for ($run = 0; $run < 10; $run++) {
                $statements = implode("\n", array_map(
                    static fn(int $statement): string => "        echo {$statement};",
                    range(0, $file * 10 + $run),
                ));
                $methods[] = "    public function run{$run}(): void\n    {\n{$statements}\n    }\n";
            }
            file_put_contents(
                $this->tmpDir . \sprintf('/src/Runs%02d.php', $file),
                \sprintf("<?php\n\nfinal class Runs%02d\n{\n%s}\n", $file, implode("\n", $methods)),
            );
        }
    }

    private function copiedClass(string $className): string
    {
        return <<<PHP
<?php

final class {$className}
{
    public function run(array \$rows, int \$limit): array
    {
        \$out = [];
        foreach (\$rows as \$key => \$row) {
            if (\$row['status'] === 'active' && \$row['score'] > \$limit) {
                \$out[\$key] = [
                    'name' => strtoupper(\$row['name']),
                    'score' => \$row['score'] * 2 + \$limit,
                    'tags' => array_values(array_filter(\$row['tags'])),
                ];
            } elseif (\$row['status'] === 'pending') {
                \$out[\$key] = null;
            }
        }
        ksort(\$out);
        return array_filter(\$out, static fn (\$v) => \$v !== null);
    }
}

PHP;
    }

    private function createHashIndexProbe(): string
    {
        $probePath = $this->tmpDir . '/hash-index-probe.php';
        file_put_contents($probePath, <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1];

use Qualimetrix\Analysis\Evidence\Duplication\Index\HashIndexBuilder;
use Qualimetrix\Core\Path\AbsolutePath;

$sourceDirectory = $argv[2];
$files = [];
foreach (new DirectoryIterator($sourceDirectory) as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $files[] = new SplFileInfo($file->getPathname());
    }
}

usort($files, static fn(SplFileInfo $left, SplFileInfo $right): int => $left->getPathname() <=> $right->getPathname());

$result = (new HashIndexBuilder())->build(
    $files,
    AbsolutePath::fromString(dirname($sourceDirectory)),
    20,
);

echo json_encode([
    'candidateBuckets' => count($result->hashIndex),
    'peakBytes' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR);
PHP);

        return $probePath;
    }

    private function createCorpus(): void
    {
        $duplicate = <<<'PHP'
<?php

function repeatedBlock(array $items): array
{
    $result = [];
    foreach ($items as $item) {
        $result[] = $item->transform();
    }

    return $result;
}
PHP;
        file_put_contents($this->tmpDir . '/src/RepeatedOne.php', $duplicate);
        file_put_contents($this->tmpDir . '/src/RepeatedTwo.php', $duplicate);

        for ($file = 0; $file < 80; $file++) {
            $functions = ["<?php\n"];
            for ($function = 0; $function < 80; $function++) {
                $functions[] = "function noise{$file}_{$function}(): int { return {$file} + {$function}; }";
            }
            file_put_contents($this->tmpDir . "/src/Noise{$file}.php", implode("\n", $functions));
        }
    }

    /**
     * What the project under test adds to the peak of the same command over
     * one trivial class. The classes, the autoloader's map and the checkout
     * path cost both runs the same, so growth of the program does not count
     * against the detector.
     *
     * @return array{string, int} the report and the added peak in bytes
     */
    private function runMeasuredAgainstATrivialProject(string $configPath, string $format): array
    {
        mkdir($this->tmpDir . '/trivial');
        file_put_contents($this->tmpDir . '/trivial/Trivial.php', "<?php\n\nfinal class Trivial {}\n");

        [, $fixedPeak] = $this->runMeasured($configPath, $format, 'trivial');
        [$stdout, $peak] = $this->runMeasured($configPath, $format, 'src');

        return [$stdout, $peak - $fixedPeak];
    }

    /**
     * @return array{string, int}
     */
    private function runMeasured(string $configPath, string $format, string $directory): array
    {
        $peakPath = $this->tmpDir . '/peak-' . $directory;
        $probePath = $this->tmpDir . '/peak-probe-' . $directory . '.php';
        file_put_contents($probePath, \sprintf(
            "<?php\nregister_shutdown_function(static function (): void {\n    file_put_contents(%s, (string) memory_get_peak_usage(true));\n});\n",
            var_export($peakPath, true),
        ));

        [$exitCode, $stdout, $stderr] = $this->runQmx($configPath, '512M', $format, $directory, ['-d', 'auto_prepend_file=' . $probePath]);

        self::assertSame(0, $exitCode, $stderr . "\n" . $stdout);
        self::assertStringNotContainsString('failed', strtolower($stderr));
        self::assertFileExists($peakPath);
        $peak = (int) file_get_contents($peakPath);
        self::assertGreaterThan(0, $peak);

        return [$stdout, $peak];
    }

    /**
     * @param list<string> $phpOptions
     *
     * @return array{int, string, string}
     */
    private function runQmx(
        string $configPath,
        string $memoryLimit = '128M',
        string $format = 'json',
        string $directory = 'src',
        array $phpOptions = [],
    ): array {
        $projectRoot = $this->projectRoot();

        return $this->runProcess([
            \PHP_BINARY,
            '-d',
            'memory_limit=' . $memoryLimit,
            '-d',
            'xdebug.mode=off',
            ...$phpOptions,
            $projectRoot . '/bin/qmx',
            'check',
            $this->tmpDir . '/' . $directory,
            '--config=' . $configPath,
            '--format=' . $format,
            '--no-progress',
            '--no-cache',
            '--workers=0',
            '--memory-limit=' . $memoryLimit,
        ]);
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private function runProcess(array $command): array
    {
        $result = ChildProcess::run($command, $this->tmpDir);

        return [$result['exitCode'], $result['stdout'], $result['stderr']];
    }

    private function projectRoot(): string
    {
        $directory = __DIR__;

        while ($directory !== \dirname($directory)) {
            if (is_file($directory . '/composer.json')) {
                self::assertFileExists($directory . '/vendor/autoload.php');
                self::assertFileExists($directory . '/bin/qmx');

                return $directory;
            }

            $directory = \dirname($directory);
        }

        self::fail('Cannot locate the project root from the Duplication test directory.');
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);

                continue;
            }

            unlink($path);
        }

        rmdir($directory);
    }
}
