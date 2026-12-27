<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Process\Process;

/**
 * `check` with a baseline, end to end: what gets captured, what a breach
 * does to the exit code, and what an entry that cannot be applied does not
 * do.
 *
 * The fixture channel is `code-smell.error-suppression` on purpose: it is an
 * occurrence channel reported at Warning severity, so the default
 * `fail_on: error` makes the promotion of a breached group visible as the difference
 * between a green run and a red one rather than as a word in the output.
 */
#[CoversClass(CheckCommand::class)]
final class CheckCommandBaselineTest extends TestCase
{
    private ?ContainerBuilder $container = null;

    private function container(): ContainerBuilder
    {
        $container = $this->container ??= (new ContainerFactory())->create();
        self::beginInvocation($container);

        return $container;
    }

    private static function beginInvocation(ContainerBuilder $container): void
    {
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        if (!$manifest instanceof ManifestSnapshotControlInterface) {
            throw new RuntimeException('The baseline command fixture has no manifest snapshot lifetime owner.');
        }
        $manifest->beginInvocation();
    }

    /**
     * Two findings on one occurrence channel of one file, one of them
     * annotated — the smallest source in which the measured set and the
     * analysis output differ.
     */
    private const string FIXTURE_WITH_ONE_IGNORED_MEMBER = <<<'PHP'
        <?php

        class Legacy
        {
            public function first(): void
            {
                echo @$this->missing();
                // @qmx-ignore-next-line code-smell.error-suppression reviewed and accepted
                echo @$this->other();
            }
        }
        PHP;

    private string $tempDir;
    private string $originalWorkingDirectory;
    private string $configPath;
    private string $baselinePath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx-baseline-check-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);

        $this->configPath = $this->tempDir . '/qmx.yaml';
        $this->baselinePath = $this->tempDir . '/baseline.json';

        // A config of its own, so the repository's `qmx.yaml` — which
        // whitelists functions for this very rule — cannot reach the fixture.
        //
        // The rule selection lives in the config file rather than on the
        // command line because `baseline:generate` accepts no flag that could
        // move the set it measures: both commands must narrow through
        // the same configuration or they are not measuring one set.
        file_put_contents($this->configPath, <<<'YAML'
            failOn: error
            onlyRules: ['code-smell.error-suppression', 'size.property-count']
            rules:
              size.property-count:
                warning: 1
                error: 2
            suppress_paths: [{regex: '.*ConfiguredPath\.php'}]
            suppress_namespaces: [{subtree: App\ConfiguredNamespace}]
            YAML . "\n");
        $workingDirectory = getcwd();
        if ($workingDirectory === false || !chdir($this->tempDir)) {
            throw new RuntimeException('Cannot enter the fixture working directory');
        }
        $this->originalWorkingDirectory = $workingDirectory;

    }

    protected function tearDown(): void
    {
        if (!chdir($this->originalWorkingDirectory)) {
            throw new RuntimeException('Cannot restore the working directory');
        }

        self::removeDirectory($this->tempDir);
    }

    /**
     * A group with one `@qmx-ignore`d member survives `generate` followed by
     * `check` without a word being reported.
     *
     * The entry's count is asserted, not just the silence: capture reads the
     * measured set, so it records the one member the run measured. Reading
     * the raw analysis output instead would store two, and the identity the
     * ceiling measures would then hold one — which is a shrink, still
     * accepted, silently wrong, and one member away from being a breach.
     */
    #[Test]
    public function itKeepsAGroupWithAnIgnoredMemberAcceptedAcrossGenerateAndCheck(): void
    {
        $this->writeFixture(self::FIXTURE_WITH_ONE_IGNORED_MEMBER);

        $this->runGenerate();

        self::assertSame([1], self::capturedCounts());

        $check = $this->runCheck(['--baseline' => $this->baselinePath]);

        self::assertSame(0, $check->getStatusCode(), $check->getDisplay());
        self::assertStringContainsString('No violations found', $check->getDisplay());
    }

    /**
     * `--no-suppression-annotations` shows what the annotations hide; it does
     * not make the run stricter about the baseline.
     *
     * Two runs over identical source: with the flag the ignored finding is
     * reported, and because the ceiling never measured it, it is reported at
     * its own Warning severity and the build stays green. Under the shape
     * this replaces, the flag removed the suppression stage from the measured
     * set: the group then held two members against an entry bounding one, and
     * the run came back with `2 errors` and exit 2 on code nobody had
     * touched. Both halves are asserted, because "green" alone would also
     * hold if the flag had silently become a no-op.
     */
    #[Test]
    public function itCombinesConfiguredAndCliExclusionsWithoutLosingBaselineAnnotationOrGit(): void
    {
        $this->writeFixture(self::FIXTURE_WITH_ONE_IGNORED_MEMBER);
        file_put_contents($this->tempDir . '/ConfiguredPath.php', "<?php\n@strlen('configured path');\n");
        file_put_contents($this->tempDir . '/ConfiguredNamespace.php', "<?php\nnamespace App\\ConfiguredNamespace;\nfinal class Fixture { public int \$first; public int \$second; }\n");
        $this->git('git init -q');
        $this->git('git config user.email test@example.com');
        $this->git('git config user.name Test');
        $this->git('git add .');
        $this->git('git commit -qm initial');

        $originalWorkingDirectory = getcwd();
        if ($originalWorkingDirectory === false || !chdir($this->tempDir)) {
            throw new RuntimeException('Unable to enter the fixture working directory');
        }

        try {
            $this->runGenerate();

            self::assertSame([1], self::capturedCounts());

            file_put_contents($this->tempDir . '/CliPath.php', "<?php\n@strlen('cli path');\n");
            file_put_contents($this->tempDir . '/CliNamespace.php', "<?php\nnamespace App\\CliNamespace;\nfinal class Fixture { public int \$first; public int \$second; }\n");
            file_put_contents($this->tempDir . '/Legacy.php', "\n", \FILE_APPEND);
            $this->git('git add -- *.php');

            $check = $this->runCheck([
                '--baseline' => $this->baselinePath,
                '--no-suppression-annotations' => true,
                '--suppress-path' => ['regex:.*CliPath\\.php'],
                '--suppress-namespace' => ['subtree:App\\CliNamespace'],
                '--report' => 'git:staged',
            ]);

            self::assertSame(0, $check->getStatusCode(), $check->getDisplay());
            self::assertStringContainsString('1 warning', $check->getDisplay());
        } finally {
            if (!chdir($originalWorkingDirectory)) {
                throw new RuntimeException('Unable to restore the original working directory');
            }
        }
    }

    /**
     * Capture reads the measured set, and nothing on a command line can widen
     * it: `baseline:generate` does not accept the flag at all, and the count
     * it writes is the one member the annotations left standing.
     *
     * Both halves matter. The refusal alone would be satisfied by a command
     * that took no options; the count alone would be satisfied by a command
     * that took the flag and happened to ignore it — which is the shape that
     * once let a capture record debt a later run could not see.
     */
    #[Test]
    public function itWritesNoEntryForAnAnnotatedFindingAndRefusesToBeAskedTo(): void
    {
        $this->writeFixture(self::FIXTURE_WITH_ONE_IGNORED_MEMBER);

        $this->runGenerate();

        self::assertSame([1], self::capturedCounts());

        $this->expectException(InvalidOptionException::class);

        $this->runGenerate(['--no-suppression-annotations' => true]);
    }

    /**
     * A group that outgrows its entry is a measured breach: every member is
     * reported, promoted to Error, and the run fails — where the same run
     * without the baseline only warns.
     */
    #[Test]
    public function itPromotesAMeasuredBreachToErrorAndFailsTheRun(): void
    {
        $this->writeFixture(<<<'PHP'
            <?php

            class Legacy
            {
                public function first(): void
                {
                    echo @$this->missing();
                }
            }
            PHP);

        $this->runGenerate();

        self::assertSame([1], self::capturedCounts());

        $this->writeFixture(<<<'PHP'
            <?php

            class Legacy
            {
                public function first(): void
                {
                    echo @$this->missing();
                    echo @$this->other();
                }
            }
            PHP);

        $withoutBaseline = $this->runCheck([]);

        self::assertSame(0, $withoutBaseline->getStatusCode(), $withoutBaseline->getDisplay());
        self::assertStringContainsString('2 warnings', $withoutBaseline->getDisplay());

        $withBaseline = $this->runCheck(['--baseline' => $this->baselinePath]);

        self::assertSame(2, $withBaseline->getStatusCode(), $withBaseline->getDisplay());
        self::assertStringContainsString('2 errors', $withBaseline->getDisplay());
    }

    #[Test]
    public function itPublishesTheSameMeasuredGroupAcrossFormats(): void
    {
        $this->writeFixture('<?php echo @file("a");');
        file_put_contents('Accepted.php', '<?php echo @file("kept");');
        $this->runGenerate();
        $this->writeFixture('<?php echo @file("a"); echo @file("b");');
        file_put_contents('Other.php', '<?php echo @file("c");');
        $plain = $this->runCheck(['--format' => 'json'], captureErrors: true);
        $unjudged = json_decode($plain->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('baseline', $unjudged);
        self::assertNull($unjudged['baseline']);
        self::assertSame([null, null, null, null], array_column($unjudged['violations'], 'baselineVerdict'));

        foreach (['json', 'html', 'summary', 'text', 'github', 'gitlab', 'checkstyle', 'sarif', 'metrics', 'health', 'suppressed'] as $format) {
            $options = ['--baseline' => $this->baselinePath, '--format' => $format];
            if ($format === 'summary') {
                $options['--detail'] = 'all';
            }
            $check = $this->runCheck($options, captureErrors: true);
            self::assertSame(2, $check->getStatusCode(), $format);
            $body = $check->getDisplay();
            if ($format === 'json' || $format === 'html') {
                if ($format === 'html') {
                    self::assertSame(1, preg_match('~<script type="application/json" id="report-data">(.*?)</script>~s', $body, $matches));
                    $body = $matches[1];
                }
                $data = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame(1, $data['baseline']['worsened']);
                self::assertSame(1, $data['baseline']['withinAccepted']);
                self::assertMatchesRegularExpression('/"baselineVerdict":\s*"no-entry"/', $body);
                self::assertMatchesRegularExpression('/"baselineVerdict":\s*"worsened"/', $body);
                self::assertMatchesRegularExpression('/"currentCount":\s*2/', $body);
                continue;
            }
            if (\in_array($format, ['metrics', 'health', 'suppressed'], true)) {
                self::assertStringNotContainsString('baselineVerdict', $body);
                self::assertStringNotContainsString('withinAccepted', $body);
                continue;
            }
            if (\in_array($format, ['summary', 'text'], true)) {
                self::assertSame(1, substr_count($body, 'Baseline: 1 entries within accepted levels.'), $format);
                $without = $this->runCheck(['--format' => $format], captureErrors: true);
                self::assertStringNotContainsString('within accepted levels', $without->getDisplay(), $format);
            }
            self::assertStringContainsString('worsened: accepted at 1 occurrence, now 2', $body, $format);
            self::assertSame(\in_array($format, ['text', 'summary'], true), str_contains($body, 'not in the baseline'), $format);
        }
    }

    #[Test]
    public function itDoesNotCompareAnAcceptedFindingRestoredAfterInlineSuppression(): void
    {
        $this->writeFixture('<?php echo @file("a");');
        $this->runGenerate();
        $this->writeFixture("<?php\n// @qmx-ignore-next-line code-smell.error-suppression reviewed\necho @file('a');");
        $check = $this->runCheck(['--format' => 'json', '--baseline' => $this->baselinePath, '--no-suppression-annotations' => true], captureErrors: true);
        $data = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('not-compared', $data['violations'][0]['baselineVerdict']);
        self::assertSame('suppressed-in-code', $data['violations'][0]['baselineReason']);
        self::assertNull($data['violations'][0]['acceptedLevel']);
        self::assertSame(1, $data['baseline']['stale']);
    }

    #[Test]
    public function itUsesTheFirstRecognisedReasonAndCountsEveryDamagedLine(): void
    {
        $this->writeFixture('<?php echo @file("a");');
        $this->runGenerate();
        $file = json_decode((string) file_get_contents($this->baselinePath), true, flags: \JSON_THROW_ON_ERROR);
        $key = array_key_first($file['entries']);
        $entry = $file['entries'][$key][0];
        $bad = $entry;
        unset($bad['count']);
        $bad['magnitudes'] = [1];
        $invalidMode = [...$entry, 'mode' => 'unknown'];
        foreach ([[$invalidMode, $bad], [$bad, $invalidMode]] as $lines) {
            $file['entries'][$key] = [...$lines, $entry, 42];
            file_put_contents($this->baselinePath, json_encode($file, \JSON_THROW_ON_ERROR));
            $check = $this->runCheck(['--format' => 'json', '--baseline' => $this->baselinePath], captureErrors: true);
            $data = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('not-compared', $data['violations'][0]['baselineVerdict']);
            self::assertSame('shape-mismatch', $data['violations'][0]['baselineReason']);
            self::assertSame(4, $data['baseline']['inert']);
            self::assertSame(0, $data['baseline']['notCompared']);
            self::assertSame(['duplicate-identity' => 1, 'malformed' => 1, 'shape-mismatch' => 1, 'unrecognized-mode' => 1], $data['baseline']['reasons']);
        }
    }

    /**
     * The other half of the ceiling rule: promotion is scoped to a *measured* breach. An
     * entry the mechanism cannot apply — here one storing magnitudes on an
     * occurrence channel, the shape a later release could introduce for a
     * whole channel at once — says nothing about the debt, so the findings
     * keep their own severity and the build stays green.
     */
    #[Test]
    public function itDoesNotPromoteWhenTheEntryCannotBeApplied(): void
    {
        $this->writeFixture(<<<'PHP'
            <?php

            class Legacy
            {
                public function first(): void
                {
                    echo @$this->missing();
                    echo @$this->other();
                }
            }
            PHP);

        $this->runGenerate();

        self::mutateEntries(static function (array $entry): array {
            // Dropping "count" keeps the scenario purely the shape mismatch
            // the docblock names, rather than also tripping the separate
            // rule that rejects "count" alongside "magnitudes".
            unset($entry['count']);
            $entry['magnitudes'] = [1];

            return $entry;
        }, $this->baselinePath);

        $check = $this->runCheck(['--baseline' => $this->baselinePath]);

        self::assertSame(0, $check->getStatusCode(), $check->getDisplay());
        self::assertStringContainsString('2 warnings', $check->getDisplay());
    }

    #[Test]
    public function itPublishesUnusedEntriesInEightFormatsAndGatesAllElevenFormats(): void
    {
        $this->writeFixture("<?php\nfinal class Clean {}\n");
        file_put_contents($this->configPath, "only_rules: ['code-smell.goto', 'baseline.unused-entry']\nsuppress_paths: [{regex: '.*'}]\nsuppress_namespaces: [{regex: '.*'}]\n");
        file_put_contents($this->baselinePath, json_encode([
            'version' => 14,
            'generated' => '2026-10-05T00:00:00+00:00',
            'scope' => ['.'],
            'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
            'entries' => [
                'file:src/Gone.php' => [['channel' => 'code-smell.goto', 'count' => 1]],
                'project:' => [['channel' => 'baseline.unused-entry', 'count' => 1]],
            ],
        ], \JSON_THROW_ON_ERROR));
        $container = (new ContainerFactory())->create();
        $declarations = $container->get(\Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface::class);
        self::assertInstanceOf(\Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface::class, $declarations);
        $baseline = (new \Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineLoader(
            new \Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineEntryParser($declarations),
        ))->load((new \Qualimetrix\Analysis\Policy\Baseline\DocumentAccess\BaselineDocumentReader())->preflight($this->baselinePath));
        $selectors = [$baseline->entries[0]->selector()->value, $baseline->inertEntries[0]->selector->value];
        $this->git('git init -q');
        $this->git('git config user.email test@example.com');
        $this->git('git config user.name Test');
        $this->git('git add .');
        $this->git('git commit -qm initial');
        $findingFormats = ['text', 'json', 'sarif', 'github', 'html', 'summary', 'checkstyle', 'gitlab'];
        foreach ([...$findingFormats, 'metrics', 'health', 'suppressed'] as $format) {
            $options = ['--baseline' => $this->baselinePath, '--format' => $format, '--report' => 'git:staged'];
            foreach (['warning' => 1, 'error' => 0, 'none' => 0] as $policy => $exit) {
                $tester = $this->runCheck([...$options, '--fail-on' => $policy], captureErrors: true, container: $container);
                self::assertStringNotContainsString('is stale', $tester->getErrorOutput());
                self::assertStringNotContainsString('is inert', $tester->getErrorOutput());
                self::assertSame($exit, $tester->getStatusCode(), $format . ': ' . $tester->getDisplay());
                $payload = $tester->getDisplay();
                if (\in_array($format, $findingFormats, true)) {
                    foreach ($selectors as $selector) {
                        self::assertStringContainsString($selector, $payload, $format);
                    }
                    self::assertStringContainsString('baseline.unused-entry', $payload, $format);
                } else {
                    foreach ($selectors as $selector) {
                        self::assertStringNotContainsString($selector, $payload, $format);
                    }
                }
            }
            self::assertSame(0, $this->runCheck($options, container: $container)->getStatusCode(), $format . ' default exit');
        }
    }

    #[Test]
    public function itKeepsAnUnselectedMetricCeilingUnmeasuredWithOrWithoutRanking(): void
    {
        $this->writeFixture('<?php class Legacy { public int $a, $b, $c; }');
        $this->runGenerate();
        $before = (string) file_get_contents($this->baselinePath);
        self::assertStringContainsString('size.property-count', $before);
        $this->git('git init -q');
        $this->git('git add Legacy.php');
        $this->git('git -c user.email=test@example.com -c user.name=Test commit -qm initial');
        $this->writeFixture('<?php class Legacy {}');
        $this->git('git add Legacy.php');
        foreach ([[], ['--report' => 'git:staged'], ['--top' => '10']] as $options) {
            $tester = $this->runCheck([
                '--only-rule' => ['architecture.circular-dependency'],
                '--baseline' => $this->baselinePath,
                '--format' => 'json',
                '--show-stale' => true,
                ...$options,
            ], captureErrors: true);
            self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
            $data = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(!isset($options['--top']), isset($data['metricsNotCollectedReason']));
            self::assertStringContainsString('1 baseline entries were not measured by this run: producer-not-measured', $tester->getErrorOutput());
            self::assertStringNotContainsString('stale', $tester->getErrorOutput());
            self::assertStringNotContainsString('resolved!', $tester->getErrorOutput());
            self::assertSame($before, file_get_contents($this->baselinePath));
        }

        file_put_contents($this->tempDir . '/Broken.php', '<?php class Broken {');
        $incomplete = $this->runCheck([
            '--only-rule' => ['architecture.circular-dependency'],
            '--baseline' => $this->baselinePath,
            '--format' => 'json',
            '--show-stale' => true,
        ], captureErrors: true);
        self::assertSame(4, $incomplete->getStatusCode(), $incomplete->getErrorOutput());
        self::assertStringContainsString('analysis-incomplete', $incomplete->getErrorOutput());
        self::assertStringNotContainsString('producer-not-measured', $incomplete->getErrorOutput());
        self::assertSame($before, file_get_contents($this->baselinePath));
    }

    #[Test]
    public function itNamesUnusedCountsWhenTheAuditRuleIsNotSelected(): void
    {
        $this->writeFixture("<?php\nfinal class Clean {}\n");
        file_put_contents($this->configPath, "only_rules: ['code-smell.goto', 'baseline.unused-entry']\n");
        file_put_contents($this->baselinePath, json_encode([
            'version' => 14, 'generated' => '2026-10-05T00:00:00+00:00', 'scope' => ['.'],
            'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
            'entries' => ['project:' => [['channel' => 'baseline.unused-entry', 'count' => 1]]],
        ], \JSON_THROW_ON_ERROR));
        foreach ([['--disable-rule' => ['baseline.unused-entry']], ['--only-rule' => ['code-smell.goto']]] as $selection) {
            $tester = $this->runCheck(['--baseline' => $this->baselinePath, '--format' => 'json', '--fail-on' => 'warning', ...$selection], captureErrors: true);
            self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('1 baseline entries are unused (0 stale, 1 inert); rule baseline.unused-entry is not selected in this run', $tester->getErrorOutput());
            self::assertStringNotContainsString('could not be applied and are not suppressing', $tester->getDisplay());
        }
    }

    #[Test]
    public function itPreservesTheIncompleteRunExitForEveryFormat(): void
    {
        $this->writeFixture("<?php\ninvalid syntax here\n");
        file_put_contents($this->configPath, "only_rules: ['code-smell.goto', 'baseline.unused-entry']\n");
        file_put_contents($this->baselinePath, json_encode([
            'version' => 14, 'generated' => '2026-10-05T00:00:00+00:00', 'scope' => ['.'],
            'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
            'entries' => ['file:src/Gone.php' => [['channel' => 'code-smell.goto', 'count' => 1]]],
        ], \JSON_THROW_ON_ERROR));
        foreach (['text', 'json', 'checkstyle', 'sarif', 'gitlab', 'github', 'html', 'summary', 'metrics', 'health', 'suppressed'] as $format) {
            $tester = $this->runCheck(['--baseline' => $this->baselinePath, '--format' => $format, '--fail-on' => 'none']);
            self::assertSame(4, $tester->getStatusCode(), $format . ': ' . $tester->getDisplay());
            if ($format === 'json') {
                $payload = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
                self::assertNull($payload['health']);
                self::assertSame(1, $payload['baseline']['unmeasured']);
                self::assertSame(['analysis-incomplete' => 1], $payload['baseline']['reasons']);
            }
            self::assertStringNotContainsString('is stale', $tester->getDisplay());
        }
    }

    #[Test]
    #[DataProvider('provideNarrowCohesionBaselineValues')]
    public function itLeavesRunDependentCohesionUncomparedOnOneFile(int $groups): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($this->configPath, <<<'YAML'
            paths: [src]
            cache: {enabled: false}
            parallel: {workers: 0}
            only_rules: [cohesion.lcom]
            rules:
              cohesion.lcom:
                warning: 2
                error: 6
                min_methods: 1
            YAML);
        $path = $this->tempDir . '/src/Twin.php';
        file_put_contents($path, self::cohesionFixture(4));
        file_put_contents($this->tempDir . '/src/Other.php', '<?php namespace App; final class Other {}');
        $this->runGenerate(['paths' => ['src']]);
        /** @var array{entries: array<string, list<array{magnitudes: list<int>}>>} $baseline */
        $baseline = json_decode((string) file_get_contents($this->baselinePath), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([4], $baseline['entries']['declaration:class:App\\Twin@src/Twin.php'][0]['magnitudes']);

        file_put_contents($path, self::cohesionFixture($groups));
        $check = $this->runCheck([
            'paths' => ['src/Twin.php'],
            '--baseline' => $this->baselinePath,
            '--format' => 'json',
        ], captureErrors: true);
        self::assertSame(0, $check->getStatusCode(), $check->getDisplay());
        /** @var array{baseline: array{notCompared: int}, summary: array{filesAnalyzed: int, violationCount: int}, projectScope: array{state: string}, violations: list<array{metricValue: int, severity: string, baselineVerdict: string, baselineReason: string}>} $report */
        $report = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['summary']['filesAnalyzed']);
        self::assertSame('narrowed', $report['projectScope']['state']);
        self::assertSame(1, $report['baseline']['notCompared']);
        self::assertStringContainsString('1 baseline entries were not compared: outside-coverage', $check->getErrorOutput());
        self::assertSame(1, $report['summary']['violationCount']);
        self::assertCount(1, $report['violations']);
        self::assertSame($groups, $report['violations'][0]['metricValue']);
        self::assertSame('warning', $report['violations'][0]['severity']);
        self::assertSame('not-compared', $report['violations'][0]['baselineVerdict']);
        self::assertSame('outside-coverage', $report['violations'][0]['baselineReason']);

        $whole = $this->runCheck([
            'paths' => ['src'],
            '--baseline' => $this->baselinePath,
            '--format' => 'json',
        ], captureErrors: true);
        self::assertSame($groups === 4 ? 0 : 2, $whole->getStatusCode(), $whole->getDisplay());
        /** @var array{violations: list<array{severity: string, baselineVerdict: string}>} $wholeReport */
        $wholeReport = json_decode($whole->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        if ($groups === 4) {
            self::assertSame([], $wholeReport['violations']);
        } else {
            self::assertSame('error', $wholeReport['violations'][0]['severity']);
            self::assertSame('worsened', $wholeReport['violations'][0]['baselineVerdict']);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function provideNarrowCohesionBaselineValues(): iterable
    {
        yield 'unchanged remains unjudged' => [4];
        yield 'growth remains unjudged' => [5];
    }

    private static function cohesionFixture(int $groups): string
    {
        $members = [];
        for ($index = 0; $index < $groups; ++$index) {
            $members[] = 'private int $field' . $index . ' = 0;';
            $members[] = 'public function part' . $index . '(): void { ++$this->field' . $index . '; }';
        }

        return '<?php namespace App; final class Twin { ' . implode(' ', $members) . ' }';
    }

    private function writeFixture(string $code): void
    {
        file_put_contents($this->tempDir . '/Legacy.php', $code . "\n");
    }

    private function git(string $command): void
    {
        Process::fromShellCommandline($command, $this->tempDir)->mustRun();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCheck(array $options, bool $captureErrors = false, ?ContainerBuilder $container = null): CommandTester
    {
        if ($container === null) {
            $container = $this->container();
        } else {
            self::beginInvocation($container);
        }

        /** @var CheckCommand $command */
        $command = $container->get(CheckCommand::class);

        $application = new Application();
        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->tempDir],
            '--config' => $this->configPath,
            '--no-progress' => true,
            ...$options,
        ], ['capture_stderr_separately' => $captureErrors]);

        return $tester;
    }

    /**
     * Capture goes through `baseline:generate`, out of the same container
     * `check` comes from — which is also what proves the command is wired and
     * reachable, not merely constructible.
     *
     * @param array<string, mixed> $options
     */
    private function runGenerate(array $options = []): CommandTester
    {
        $container = $this->container();

        /** @var BaselineGenerateCommand $command */
        $command = $container->get(BaselineGenerateCommand::class);

        $application = new Application();
        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute([
            'baseline' => $this->baselinePath,
            'paths' => [$this->tempDir],
            '--config' => $this->configPath,
            ...$options,
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return $tester;
    }

    /**
     * @return list<int>
     */
    private function capturedCounts(): array
    {
        /** @var array{entries: array<string, list<array{count: int}>>} $data */
        $data = json_decode((string) file_get_contents($this->baselinePath), true, flags: \JSON_THROW_ON_ERROR);

        $counts = [];

        foreach ($data['entries'] as $entries) {
            foreach ($entries as $entry) {
                $counts[] = $entry['count'];
            }
        }

        return $counts;
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutate
     */
    private static function mutateEntries(callable $mutate, string $path): void
    {
        /** @var array{entries: array<string, list<array<string, mixed>>>} $data */
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);

        foreach ($data['entries'] as $symbolKey => $entries) {
            $data['entries'][$symbolKey] = array_map($mutate, $entries);
        }

        file_put_contents($path, json_encode($data, \JSON_THROW_ON_ERROR));
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;

            if (is_dir($path) && !is_link($path)) {
                self::removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
