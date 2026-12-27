<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Fixtures\BaselineCliFixture;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * End-to-end baseline lifecycle checks over repository-shaped projects.
 *
 * Unit tests cover individual ceiling decisions. These cases cross the real
 * CLI, configuration, analysis and persisted baseline seams where a correct
 * local predicate can still measure or address the wrong thing.
 */
final class BaselineLifecycleTest extends TestCase
{
    #[Test]
    public function itRoundTripsARepositoryShapedProjectWithAnIgnoredGroupMember(): void
    {
        $project = BaselineCliFixture::from('dogfood');

        try {
            $paths = [$project->root . '/src'];
            $bare = $project->check($paths);
            self::assertStringContainsString('1 warning', $bare->getDisplay());

            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            $entries = self::entries($project->baselinePath);
            self::assertSame([1], array_column($entries, 'count'));

            $checked = $project->checkWithSeparatedDiagnostics($paths, ['--baseline' => $project->baselinePath]);
            self::assertSame(Command::SUCCESS, $checked->getStatusCode(), $checked->getDisplay());
            self::assertStringContainsString('No violations found', $checked->getDisplay());
        } finally {
            $project->remove();
        }
    }

    /**
     * Each copy of a block is an entry of its own, so repairing one copy
     * leaves its entry stale and the other copies accepted.
     */
    #[Test]
    public function itReportsARepairedCopyAsStaleAndKeepsTheOtherCopiesAccepted(): void
    {
        $project = BaselineCliFixture::from('duplication');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            file_put_contents(
                $project->root . '/A.php',
                <<<'PHP'
                <?php

                namespace BaselineFixture\Duplication;

                final class Alpha
                {
                    public function unique(int $value): int
                    {
                        return $value * $value;
                    }
                }
                PHP,
            );

            $checked = $project->checkWithSeparatedDiagnostics($paths, ['--baseline' => $project->baselinePath]);
            self::assertSame(Command::SUCCESS, $checked->getStatusCode(), $checked->getDisplay());
            self::assertStringContainsString('1 baseline entries are unused (1 stale, 0 inert); rule baseline.unused-entry is not selected in this run.', $checked->getErrorOutput());
            self::assertStringContainsString('No violations found', $checked->getDisplay());
        } finally {
            $project->remove();
        }
    }

    /**
     * The block's identity is its whole matched token sequence, so an edit
     * that lengthens the match in every copy is a new block: every accepted
     * copy's entry goes stale and each copy reports afresh.
     */
    #[Test]
    public function itReKeysADuplicateWhoseMatchedTokensChangeInEveryCopy(): void
    {
        $project = BaselineCliFixture::from('duplication');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            foreach (['A.php', 'B.php', 'C.php'] as $file) {
                $path = $project->root . '/' . $file;
                $source = (string) file_get_contents($path);
                $grown = str_replace(
                    "        return \$fourth * 5;\n",
                    "        \$fifth = \$fourth - 6;\n        return \$fifth * 5;\n",
                    $source,
                );
                self::assertNotSame($source, $grown);
                file_put_contents($path, $grown);
            }

            $checked = $project->checkWithSeparatedDiagnostics($paths, ['--baseline' => $project->baselinePath]);
            self::assertStringContainsString('3 violations (3 warnings)', $checked->getDisplay());
            self::assertStringContainsString('3 baseline entries are unused (3 stale, 0 inert); rule baseline.unused-entry is not selected in this run.', $checked->getErrorOutput());
        } finally {
            $project->remove();
        }
    }

    /**
     * A copy-paste of an accepted block is more of the same debt, and the
     * baseline has to see it: each copy is a finding of its own, so a fourth
     * copy of a block accepted with three is a new finding, reported on the
     * new copy alone and at the copy's own severity, while the three accepted
     * copies stay accepted.
     */
    #[Test]
    public function itReportsANewCopyOfAnAcceptedDuplicateBlock(): void
    {
        $project = BaselineCliFixture::from('duplication');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            file_put_contents(
                $project->root . '/D.php',
                str_replace('class Beta', 'class Delta', (string) file_get_contents($project->root . '/B.php')),
            );

            $checked = $project->checkWithSeparatedDiagnostics($paths, [
                '--baseline' => $project->baselinePath,
                '--format' => 'json',
                '--fail-on' => 'warning',
            ]);
            self::assertSame(1, $checked->getStatusCode(), $checked->getDisplay());

            /** @var array{summary: array{errorCount: int, warningCount: int}, violations: list<array{rule: string, file: string, severity: string, message: string, acceptedLevel: mixed}>} $report */
            $report = json_decode($checked->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame([0, 1], [$report['summary']['errorCount'], $report['summary']['warningCount']], 'exit 1 is the warning');
            self::assertCount(1, $report['violations'], $checked->getDisplay());
            [$newCopy] = $report['violations'];
            self::assertSame('D.php', basename($newCopy['file']));
            self::assertSame('duplication.clone', $newCopy['rule']);
            self::assertSame('warning', $newCopy['severity']);
            self::assertNull($newCopy['acceptedLevel']);
            self::assertStringContainsString('4 occurrences', $newCopy['message']);
            self::assertStringNotContainsString('baseline entries did not appear in this run', $checked->getErrorOutput());
        } finally {
            $project->remove();
        }
    }

    /**
     * A normal repair removes one of two copies, which leaves the other one
     * no duplicate either. It must not turn a clean baseline run red; the
     * entries of the repaired block's two copies are reported stale.
     */
    #[Test]
    public function itKeepsTheBuildGreenAfterDeletingOneOfTwoBaselinedDuplicateBlocks(): void
    {
        $project = BaselineCliFixture::from('duplication-repair');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            $captured = self::aggregateForChannel($project->baselinePath, 'duplication.clone');
            self::assertSame(4, $captured['count']);
            self::assertSame([11, 11, 15, 15], $captured['magnitudes']);

            file_put_contents($project->root . '/Three.php', self::uniqueClass('Three'));

            $currentBaseline = $project->root . '/after-repair.json';
            $measured = $project->generateAt($currentBaseline, $paths);
            self::assertSame(Command::SUCCESS, $measured->getStatusCode(), $measured->getDisplay());
            $survivor = self::aggregateForChannel($currentBaseline, 'duplication.clone');
            self::assertSame(2, $survivor['count']);
            self::assertSame([15, 15], $survivor['magnitudes']);

            $checked = $project->checkWithSeparatedDiagnostics($paths, ['--baseline' => $project->baselinePath]);
            self::assertSame(Command::SUCCESS, $checked->getStatusCode(), $checked->getDisplay());
            self::assertStringContainsString('2 baseline entries are unused (2 stale, 0 inert); rule baseline.unused-entry is not selected in this run.', $checked->getErrorOutput());
            self::assertStringContainsString('No violations found', $checked->getDisplay());
        } finally {
            $project->remove();
        }
    }

    #[Test]
    public function itListsSeveralManualRepairsAndRemovesOnlyTheirNamedSelectors(): void
    {
        $project = BaselineCliFixture::from('cleanup');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            file_put_contents($project->root . '/First.php', self::repairedClass('First'));
            file_put_contents($project->root . '/Second.php', self::repairedClass('Second'));

            $bytesBeforeListing = (string) file_get_contents($project->baselinePath);
            $before = self::entriesBySubject($project->baselinePath);
            $cleanup = $project->cleanup($paths);
            self::assertSame(Command::SUCCESS, $cleanup->getStatusCode(), $cleanup->getDisplay());
            self::assertSame($bytesBeforeListing, file_get_contents($project->baselinePath));
            self::assertSame($before, self::entriesBySubject($project->baselinePath));
            $firstSelector = self::selectorFor($cleanup->getDisplay(), 'First.php');
            $secondSelector = self::selectorFor($cleanup->getDisplay(), 'Second.php');
            self::assertStringNotContainsString('Kept.php', $cleanup->getDisplay());

            $removed = $project->cleanup($paths, [
                '--remove' => [$firstSelector, $secondSelector],
            ]);
            self::assertSame(Command::SUCCESS, $removed->getStatusCode(), $removed->getDisplay());
            self::assertStringContainsString('Removed 2 entries; 1 remains', $removed->getDisplay());
            self::assertStringContainsString($firstSelector, $removed->getDisplay());
            self::assertStringContainsString($secondSelector, $removed->getDisplay());

            $remaining = self::entriesBySubject($project->baselinePath);
            self::assertCount(1, $remaining);
            self::assertStringContainsString('@Kept.php', (string) array_key_first($remaining));
        } finally {
            $project->remove();
        }
    }

    /**
     * A selector narrowed to one level leaves the rule running everywhere
     * else, and the entry's own level decides whether its absence was
     * measured. The deleted class is the legitimate neighbour: its class-level
     * entries were measured and are gone, and must still read so.
     */
    #[Test]
    public function itSaysAnEntryWasNotMeasuredWhenASelectorSwitchedItsLevelOff(): void
    {
        $project = BaselineCliFixture::from('level-narrowed');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            self::removeTree($project->root . '/Gone');

            $cleanup = $project->cleanup($paths, ['--disable-rule' => ['health.maintainability:namespace']]);
            self::assertSame(Command::SUCCESS, $cleanup->getStatusCode(), $cleanup->getDisplay());

            self::assertSame([
                'declaration:callable:LevelFixture\Gone\Third::pick@Gone/Third.php complexity.ccn' => self::NOTHING_REPORTED,
                'declaration:class:LevelFixture\Gone\Third@Gone/Third.php complexity.ccn' => self::NOTHING_REPORTED,
                'declaration:class:LevelFixture\Gone\Third@Gone/Third.php health.maintainability' => self::NOTHING_REPORTED,
                'ns:LevelFixture health.maintainability' => self::NOT_MEASURED,
                'ns:LevelFixture\Gone health.maintainability' => self::NOT_MEASURED,
                'ns:LevelFixture\Kept health.maintainability' => self::NOT_MEASURED,
            ], self::candidateReasons($cleanup->getDisplay()));

            $projectNarrowed = $project->cleanup($paths, ['--disable-rule' => ['health.maintainability:project']]);
            self::assertSame(Command::SUCCESS, $projectNarrowed->getStatusCode(), $projectNarrowed->getDisplay());

            self::assertSame([
                'declaration:callable:LevelFixture\Gone\Third::pick@Gone/Third.php complexity.ccn' => self::NOTHING_REPORTED,
                'declaration:class:LevelFixture\Gone\Third@Gone/Third.php complexity.ccn' => self::NOTHING_REPORTED,
                'declaration:class:LevelFixture\Gone\Third@Gone/Third.php health.maintainability' => self::NOTHING_REPORTED,
                'ns:LevelFixture\Gone health.maintainability' => self::NOTHING_REPORTED,
                'project: health.maintainability' => self::NOT_MEASURED,
            ], self::candidateReasons($projectNarrowed->getDisplay()));
        } finally {
            $project->remove();
        }
    }

    /**
     * The same question when configuration, not a selector, switched the
     * level off: `class: { enabled: false }` leaves the callable level
     * running and still reporting.
     */
    #[Test]
    public function itSaysAnEntryWasNotMeasuredWhenConfigurationSwitchedItsLevelOff(): void
    {
        $project = BaselineCliFixture::from('level-narrowed');

        try {
            $paths = [$project->root];
            $generated = $project->generate($paths);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());

            $config = $project->root . '/qmx.yaml';
            file_put_contents($config, str_replace(
                "      max_error: 99\n",
                "      max_error: 99\n      enabled: false\n",
                (string) file_get_contents($config),
            ));

            $cleanup = $project->cleanup($paths);
            self::assertSame(Command::SUCCESS, $cleanup->getStatusCode(), $cleanup->getDisplay());

            self::assertSame([
                'declaration:class:LevelFixture\Gone\Third@Gone/Third.php complexity.ccn' => self::NOT_MEASURED,
                'declaration:class:LevelFixture\Kept\First@Kept/First.php complexity.ccn' => self::NOT_MEASURED,
                'declaration:class:LevelFixture\Kept\Second@Kept/Second.php complexity.ccn' => self::NOT_MEASURED,
            ], self::candidateReasons($cleanup->getDisplay()));
        } finally {
            $project->remove();
        }
    }

    #[Test]
    public function itKeepsTheNamespaceCboCeilingWhileOnlyClassCboRuns(): void
    {
        $cwd = getcwd();
        self::assertIsString($cwd);
        $directory = TempDirectory::create('qmx-cbo-baseline-');
        try {
            chdir($directory);
            mkdir('src', 0o700);
            $config = "onlyRules: [coupling.cbo]\n";
            $optIn = $config . "rules:\n  coupling.cbo:\n    namespace: {enabled: true}\n";
            file_put_contents('qmx.yaml', $optIn);

            // Three own classes meet the namespace floor. Only Service owns the edges.
            $source = "<?php\nnamespace App;\nclass First {}\nclass Second {}\nclass Service {\n";
            foreach (range(1, 14) as $i) {
                $source .= "    public function use{$i}(\\Dep{$i}\\X \$x): void {}\n";
            }
            file_put_contents('src/Service.php', $source . "}\n");
            $baseline = ['baseline' => 'baseline.json'];
            $generated = self::command(BaselineGenerateCommand::class, $baseline);
            self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());
            $before = file_get_contents('baseline.json');
            self::assertIsString($before);
            $entries = json_decode($before, true, flags: \JSON_THROW_ON_ERROR)['entries'];
            self::assertSame([['channel' => 'coupling.cbo', 'magnitudes' => [14]]], $entries['ns:App']);

            file_put_contents('qmx.yaml', $config);
            file_put_contents('src/Service.php', $source . "    public function use15(\\Dep15\\X \$x): void {}\n}\n");
            $options = ['--baseline' => 'baseline.json', '--format' => 'json', '--no-progress' => true];
            $check = self::command(CheckCommand::class, $options, separateDiagnostics: true);
            self::assertSame(2, $check->getStatusCode(), $check->getDisplay());
            self::assertStringContainsString('1 baseline entries were not measured by this run: producer-not-measured', $check->getErrorOutput());
            $findings = self::violations($check);
            self::assertSame(['declaration:class:App\Service@src/Service.php'], array_column($findings, 'subject'));
            self::assertSame('coupling.cbo', $findings[0]['channel']);
            self::assertSame('worsened', $findings[0]['baselineVerdict']);

            $update = self::command(BaselineUpdateCommand::class, $baseline);
            self::assertSame(Command::SUCCESS, $update->getStatusCode(), $update->getDisplay());
            self::assertStringContainsString('not compared  ns:App coupling.cbo (unmeasured: producer-not-measured)', $update->getDisplay());
            self::assertSame($before, file_get_contents('baseline.json'));

            $cleanup = self::command(BaselineCleanupCommand::class, $baseline);
            self::assertSame(Command::SUCCESS, $cleanup->getStatusCode(), $cleanup->getDisplay());
            self::assertSame(['ns:App coupling.cbo' => self::NOT_MEASURED], self::candidateReasons($cleanup->getDisplay()));
            self::assertSame($before, file_get_contents('baseline.json'));

            file_put_contents('qmx.yaml', $optIn);
            $restored = self::command(CheckCommand::class, $options, separateDiagnostics: true);
            self::assertSame(2, $restored->getStatusCode(), $restored->getDisplay());
            $bySubject = array_column(self::violations($restored), null, 'subject');
            self::assertSame('coupling.cbo', $bySubject['ns:App']['channel']);
            self::assertSame(15, $bySubject['ns:App']['metricValue']);
            self::assertSame('worsened', $bySubject['ns:App']['baselineVerdict']);
            self::assertSame('error', $bySubject['ns:App']['severity']);
        } finally {
            chdir($cwd);
            TempDirectory::remove($directory);
        }
    }

    /**
     * A version 14 file named closures by their rank among all closures of the
     * file. `{closure#2}` was the closure nested in the first group; the second
     * group's own closure holds that name now.
     */
    #[Test]
    public function itStopsAVersionFourteenClosureEntryFromAcceptingTheClosureThatHoldsItsNameNow(): void
    {
        $this->inClosureProject(function (): void {
            self::writeClosureBaseline(15, [self::REUSED_CLOSURE, self::SERVICE_METHOD]);
            self::assertSame(['src/routes.php:4'], self::reportedClosures(), 'the same key under the current version binds by name');

            self::writeClosureBaseline(14, [self::REUSED_CLOSURE, self::SERVICE_METHOD]);
            $check = self::command(CheckCommand::class, ['--baseline' => 'baseline.json', '--format' => 'json', '--only-rule' => [self::DEBUG_CODE, 'baseline.unused-entry']]);
            self::assertSame(2, $check->getStatusCode(), $check->getDisplay());
            $violations = self::violations($check);
            self::assertSame(['src/routes.php:4', 'src/routes.php:7'], self::locations($violations, self::DEBUG_CODE));
            $audit = array_values(array_filter($violations, static fn(array $finding): bool => $finding['channel'] === 'baseline.unused-entry'));
            self::assertCount(1, $audit);
            self::assertStringContainsString(self::REUSED_CLOSURE, $audit[0]['message']);
            self::assertStringContainsString('retired closure identity', $audit[0]['message']);
        });
    }

    #[Test]
    public function itListsRetiredClosureEntriesAndWritesOnlyOnceAllOfThemAreRemoved(): void
    {
        $this->inClosureProject(function (): void {
            self::writeClosureBaseline(14, [self::REUSED_CLOSURE, self::VACATED_CLOSURE, self::SERVICE_METHOD]);
            $before = (string) file_get_contents('baseline.json');

            $cleanup = self::command(BaselineCleanupCommand::class, ['baseline' => 'baseline.json']);
            self::assertSame(Command::SUCCESS, $cleanup->getStatusCode(), $cleanup->getDisplay());
            preg_match_all('/^  ([0-9a-f]{12})  .*retired closure identity/m', $cleanup->getDisplay(), $matches);
            $selectors = $matches[1];
            self::assertCount(2, $selectors, $cleanup->getDisplay());
            self::assertSame($before, file_get_contents('baseline.json'));

            $update = self::command(BaselineUpdateCommand::class, ['baseline' => 'baseline.json', '--accept-new' => [self::DEBUG_CODE]]);
            self::assertSame(3, $update->getStatusCode(), $update->getDisplay());
            self::assertStringContainsString('--remove=' . $selectors[0] . ' --remove=' . $selectors[1], $update->getDisplay());
            self::assertSame($before, file_get_contents('baseline.json'));

            $partial = self::command(BaselineCleanupCommand::class, ['baseline' => 'baseline.json', '--remove' => [$selectors[0]]]);
            self::assertSame(3, $partial->getStatusCode(), $partial->getDisplay());
            self::assertStringContainsString('--remove=' . $selectors[1], $partial->getDisplay());
            self::assertSame($before, file_get_contents('baseline.json'));

            $removal = self::command(BaselineCleanupCommand::class, ['baseline' => 'baseline.json', '--remove' => $selectors]);
            self::assertSame(Command::SUCCESS, $removal->getStatusCode(), $removal->getDisplay());
            $written = json_decode((string) file_get_contents('baseline.json'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(15, $written['version']);
            self::assertSame([self::SERVICE_METHOD], array_keys($written['entries']));
            self::assertSame(['src/routes.php:4', 'src/routes.php:7'], self::reportedClosures());
        });
    }

    /** Two branches that both accepted one closure finding merge into two entries of one identity. */
    #[Test]
    public function itRemovesDuplicatedRetiredClosureEntriesWithTheirSharedSelector(): void
    {
        $this->inClosureProject(function (): void {
            self::writeClosureBaseline(14, [self::REUSED_CLOSURE, self::REUSED_CLOSURE, self::VACATED_CLOSURE, self::SERVICE_METHOD]);

            $check = self::command(CheckCommand::class, ['--baseline' => 'baseline.json', '--format' => 'json', '--only-rule' => [self::DEBUG_CODE, 'baseline.unused-entry']]);
            $audit = array_values(array_filter(self::violations($check), static fn(array $finding): bool => $finding['channel'] === 'baseline.unused-entry'));
            self::assertCount(2, $audit, $check->getDisplay());
            $duplicated = array_values(array_filter($audit, static fn(array $finding): bool => str_contains($finding['message'], self::REUSED_CLOSURE)));
            self::assertCount(1, $duplicated);
            self::assertStringContainsString('2 contenders', $duplicated[0]['message']);

            $cleanup = self::command(BaselineCleanupCommand::class, ['baseline' => 'baseline.json']);
            preg_match_all('/^  ([0-9a-f]{12})  .*retired closure identity/m', $cleanup->getDisplay(), $matches);
            $selectors = array_values(array_unique($matches[1]));
            self::assertCount(2, $selectors, $cleanup->getDisplay());
            foreach ($audit as $finding) {
                self::assertStringContainsString('--remove=' . $selectors[0] . ' --remove=' . $selectors[1], $finding['recommendation']);
            }

            $removal = self::command(BaselineCleanupCommand::class, ['baseline' => 'baseline.json', '--remove' => $selectors]);
            self::assertSame(Command::SUCCESS, $removal->getStatusCode(), $removal->getDisplay());
            $written = json_decode((string) file_get_contents('baseline.json'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(15, $written['version']);
            self::assertSame([self::SERVICE_METHOD], array_keys($written['entries']));
        });
    }

    private const string DEBUG_CODE = 'code-smell.debug-code';
    private const string REUSED_CLOSURE = 'declaration:func::{closure#2}@src/routes.php';
    private const string VACATED_CLOSURE = 'declaration:func::{closure#4}@src/routes.php';
    private const string SERVICE_METHOD = 'declaration:callable:App\\Service::run@src/Service.php';

    /** @param callable(): void $scenario */
    private function inClosureProject(callable $scenario): void
    {
        $directory = TempDirectory::create('qmx-closure-migration-');
        $cwd = getcwd();
        self::assertIsString($cwd);
        try {
            mkdir($directory . '/src', 0o700);
            file_put_contents($directory . '/src/routes.php', <<<'PHP'
                <?php

                Route::group(function () {
                    Route::get('/a', function () { var_dump(1); });
                });
                Route::group(function () {
                    var_dump(2);
                    Route::get('/b', function () { return 2; });
                });
                PHP);
            file_put_contents($directory . '/src/Service.php', <<<'PHP'
                <?php

                namespace App;

                final class Service
                {
                    public function run(): void
                    {
                        var_dump(3);
                    }
                }
                PHP);
            chdir($directory);
            $scenario();
        } finally {
            chdir($cwd);
            TempDirectory::remove($directory);
        }
    }

    /** @param list<string> $subjects */
    private static function writeClosureBaseline(int $version, array $subjects): void
    {
        $counts = array_count_values($subjects);
        $blocks = [];
        foreach ($counts as $subject => $repeats) {
            $lines = [];
            for ($count = 1; $count <= $repeats; ++$count) {
                $lines[] = \sprintf('      {"channel":"%s","occurrence":"9d9a9bef4ea8a01f","count":%d}', self::DEBUG_CODE, $count);
            }
            $blocks[] = '    ' . json_encode((string) $subject, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . ": [\n" . implode(",\n", $lines) . "\n    ]";
        }
        file_put_contents('baseline.json', "{\n  \"version\": {$version},\n  \"generated\": \"2026-10-01T00:00:00+00:00\",\n"
            . "  \"scope\": [\"src\"],\n  \"exclusions\": {\"patterns\":[],\"generated\":\"excluded\"},\n"
            . "  \"entries\": {\n" . implode(",\n", $blocks) . "\n  }\n}\n");
    }

    /** @return list<string> */
    private static function reportedClosures(): array
    {
        $check = self::command(CheckCommand::class, ['--baseline' => 'baseline.json', '--format' => 'json', '--only-rule' => [self::DEBUG_CODE]]);
        self::assertSame(2, $check->getStatusCode(), $check->getDisplay());

        return self::locations(self::violations($check), self::DEBUG_CODE);
    }

    /** @return list<array<string, mixed>> */
    private static function violations(CommandTester $check): array
    {
        $report = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);

        return $report['violations'];
    }

    /**
     * @param list<array<string, mixed>> $violations
     *
     * @return list<string>
     */
    private static function locations(array $violations, string $channel): array
    {
        $locations = [];
        foreach ($violations as $finding) {
            if ($finding['channel'] === $channel) {
                $locations[] = $finding['file'] . ':' . $finding['line'];
            }
        }
        sort($locations);

        return $locations;
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $options
     */
    private static function command(string $class, array $options, bool $separateDiagnostics = false): CommandTester
    {
        $command = (new ContainerFactory())->create()->get($class);
        self::assertInstanceOf(Command::class, $command);
        $tester = new CommandTester($command);
        $tester->execute(
            ['paths' => ['src'], '--no-cache' => true, '--workers' => '0', ...$options],
            ['capture_stderr_separately' => $separateDiagnostics],
        );

        return $tester;
    }

    private const string NOTHING_REPORTED = 'stale: nothing reported for this identity';
    private const string NOT_MEASURED = 'unmeasured: this invocation did not run the rule for this channel at this level';

    /**
     * Each listed candidate's description mapped to the reason it is listed
     * under, in listing order. A declaration subject names its file relative
     * to the working directory, so the temporary root is cut off it.
     *
     * @return array<string, string>
     */
    private static function candidateReasons(string $display): array
    {
        preg_match_all('~^\s+[0-9a-f]{12}\s+(.+?)\s+\((.+)\)$~m', $display, $matches, \PREG_SET_ORDER);

        $reasons = [];
        foreach ($matches as $match) {
            $reasons[(string) preg_replace('~@\S*?/((?:Gone|Kept)/)~', '@$1', $match[1])] = $match[2];
        }

        return $reasons;
    }

    private static function removeTree(string $directory): void
    {
        foreach ((array) glob($directory . '/*') as $file) {
            unlink((string) $file);
        }

        rmdir($directory);
    }

    /**
     * @return list<array{count?: int, channel: string, magnitudes?: list<int|float>}>
     */
    private static function entries(string $baselinePath): array
    {
        /** @var array{entries: array<string, list<array{count?: int, channel: string, magnitudes?: list<int|float>}>>} $baseline */
        $baseline = json_decode((string) file_get_contents($baselinePath), true, flags: \JSON_THROW_ON_ERROR);

        return array_merge(...array_values($baseline['entries']));
    }

    /**
     * @return array<string, array{count: int, channel: string}>
     */
    private static function entriesBySubject(string $baselinePath): array
    {
        /** @var array<string, array{count: int, channel: string}> $bySubject */
        $bySubject = [];

        /** @var array{entries: array<string, list<array{count: int, channel: string}>>} $baseline */
        $baseline = json_decode((string) file_get_contents($baselinePath), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($baseline['entries'] as $subject => $entries) {
            $bySubject[$subject] = $entries[0];
        }

        ksort($bySubject);

        return $bySubject;
    }

    private static function selectorFor(string $display, string $file): string
    {
        preg_match('~([0-9a-f]{12}).*' . preg_quote($file, '~') . '~', $display, $matches);

        self::assertArrayHasKey(1, $matches, $display);

        return $matches[1];
    }

    /**
     * @return array{count: int, channel: string, magnitudes: list<int|float>}
     */
    private static function aggregateForChannel(string $baselinePath, string $channel): array
    {
        $count = 0;
        $magnitudes = [];

        foreach (self::entries($baselinePath) as $entry) {
            if ($entry['channel'] === $channel && isset($entry['magnitudes'])) {
                // A magnitude-shaped entry does not write "count" — its
                // count is the length of the list it already carries.
                $count += \count($entry['magnitudes']);
                $magnitudes = [...$magnitudes, ...$entry['magnitudes']];
            }
        }

        if ($magnitudes === []) {
            self::fail("No captured entry for {$channel}.");
        }

        sort($magnitudes, \SORT_NUMERIC);

        return ['count' => $count, 'channel' => $channel, 'magnitudes' => $magnitudes];
    }

    private static function uniqueClass(string $class): string
    {
        return str_replace('{{class}}', $class, <<<'PHP'
            <?php

            namespace BaselineFixture\DuplicationRepair;

            final class {{class}}
            {
                public function unique(int $value): int
                {
                    return $value * $value;
                }
            }
            PHP);
    }

    private static function repairedClass(string $class): string
    {
        return <<<PHP
            <?php

            namespace BaselineFixture\\Cleanup;

            final class {$class}
            {
                public function execute(): void
                {
                }
            }
            PHP;
    }
}
