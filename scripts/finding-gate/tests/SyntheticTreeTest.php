<?php

declare(strict_types=1);

namespace QmxFindingGate\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use QmxFindingGate\Fs;
use QmxFindingGate\Gate;
use QmxFindingGate\GateError;
use QmxFindingGate\GateReport;
use QmxFindingGate\Options;
use QmxFindingGate\Process;
use QmxFindingGate\SyntheticTree;

final class SyntheticTreeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__) . '/classes.php';
    }

    #[Test]
    public function itRequiresAnExactKnownInvocationAndExposesTheChildEnvironment(): void
    {
        $tree = SyntheticTree::clean();
        $tree['answers']['tree|rules'] = ['env' => true];
        $root = SyntheticTree::create($tree);
        $cache = Fs::temporaryDirectory('replay-cache-');
        try {
            $unknown = Process::run([\PHP_BINARY, $root . '/bin/qmx', 'rules'], $root, environmentAdditions: ['QMX_GATE_INVOCATION' => 'tree|unknown']);
            self::assertSame(70, $unknown['exit']);
            self::assertStringContainsString('no answer', $unknown['stderr']);
            $known = Process::run([\PHP_BINARY, $root . '/bin/qmx', 'rules'], $root, environmentAdditions: ['QMX_GATE_INVOCATION' => 'tree|rules', 'XDG_CACHE_HOME' => $cache]);
            self::assertSame(0, $known['exit']);
            self::assertSame(['invocation' => 'tree|rules', 'cache' => $cache, 'locale' => 'C', 'timezone' => 'UTC', 'argv' => ['rules'], 'cwd' => $root], json_decode($known['stdout'], true, 512, \JSON_THROW_ON_ERROR));
        } finally {
            SyntheticTree::remove($root);
            Fs::removeRecursively($cache);
        }
    }

    #[Test]
    public function itBuildsSyntheticRepositoriesWithInheritedAutomaticMaintenanceDisabled(): void
    {
        $before = self::gitConfigurationEnvironment();
        self::replaceGitConfigurationEnvironment([]);
        $root = null;

        try {
            $root = SyntheticTree::create(SyntheticTree::clean());
            foreach (['maintenance.auto' => 'false', 'gc.auto' => '0'] as $key => $expected) {
                $effective = Process::run(['git', 'config', '--get', $key], $root);
                self::assertSame(0, $effective['exit'], $effective['stderr']);
                self::assertSame($expected . "\n", $effective['stdout']);

                $local = Process::run(['git', 'config', '--local', '--get', $key], $root);
                self::assertSame(1, $local['exit'], $local['stderr']);
                self::assertSame('', $local['stdout']);
            }
        } finally {
            if ($root !== null) {
                SyntheticTree::remove($root);
            }
            self::replaceGitConfigurationEnvironment($before);
        }
    }

    #[Test]
    public function itPublishesOneSortedSarifCatalogEntryPerCode(): void
    {
        $tree = SyntheticTree::clean();
        $first = SyntheticTree::finding($tree['tuple'], 'replay.alpha', 'declaration:callable:Replay\\Alpha::run@src/Alpha.php');
        $second = SyntheticTree::finding($tree['tuple'], 'replay.alpha', 'declaration:callable:Replay\\Beta::run@src/Beta.php');
        $third = SyntheticTree::finding($tree['tuple'], 'replay.before', 'declaration:callable:Replay\\Before::run@src/Before.php');
        $tree['findings']['alpha'] = [$first, $second, $third];
        $root = SyntheticTree::create($tree);
        try {
            $result = Process::run(
                [\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'sarif'],
                $root,
                environmentAdditions: ['QMX_GATE_INVOCATION' => 'case:alpha|format:sarif'],
            );
            self::assertSame(0, $result['exit']);
            $report = json_decode($result['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            $run = $report['runs'][0];
            self::assertSame([['id' => 'replay.alpha'], ['id' => 'replay.before']], $run['tool']['driver']['rules']);
            self::assertSame([0, 0, 1], array_column($run['results'], 'ruleIndex'));
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itReplaysFullRankingsAndPhysicalFindingsSeparatelyFromTheOriginalSlice(): void
    {
        $tree = SyntheticTree::clean();
        $tree['findings']['alpha'] = [];
        for ($index = 0; $index < 12; ++$index) {
            $tree['findings']['alpha'][] = SyntheticTree::finding($tree['tuple'], 'replay.alpha', 'declaration:callable:Replay\\Alpha::run' . $index . '@src/Alpha.php');
        }
        $root = SyntheticTree::create($tree);
        try {
            $argv = [\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'json', '--top=0', '--top=3', '--detail=1'];
            $environment = ['QMX_GATE_INVOCATION' => 'case:alpha|format:json'];
            $original = json_decode(Process::run($argv, $root, environmentAdditions: $environment)['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertCount(1, $original['violations']);
            self::assertCount(3, $original['topIssues']);
            self::assertSame(['total' => 12, 'shown' => 1, 'limit' => 1, 'truncated' => true, 'byRule' => ['replay.alpha' => 12]], $original['violationsMeta']);
            $ranked = json_decode(Process::run([...$argv, '--top=13'], $root, environmentAdditions: [...$environment, 'QMX_GATE_CAPTURE' => 'ranked'])['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame($original['violations'], $ranked['violations']);
            self::assertCount(12, $ranked['topIssues']);
            $physical = json_decode(Process::run([\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'json', '--detail=all', '--format-opt=violations=all', '--top=13'], $root, environmentAdditions: [...$environment, 'QMX_GATE_CAPTURE' => 'physical'])['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertCount(12, $physical['violations']);
            self::assertFalse($physical['violationsMeta']['truncated']);
            self::assertSame($ranked['topIssues'], $physical['topIssues']);
            $summary = Process::run([\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'summary', '--top=0', '--top=3'], $root, environmentAdditions: ['QMX_GATE_INVOCATION' => 'case:alpha|format:summary']);
            self::assertSame(3, preg_match_all('/^  [0-9]+\. \[/m', $summary['stdout']));
            $emptyTop = Process::run([\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'summary', '--top=0'], $root, environmentAdditions: ['QMX_GATE_INVOCATION' => 'case:alpha|format:summary']);
            self::assertSame("Analysis complete\n", $emptyTop['stdout']);
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itKeepsIndependentPrivateAnswerOverridesAndTheirOwnMetadata(): void
    {
        $tree = SyntheticTree::clean();
        $tree['candidateAnswers']['case:alpha|format:json'] = [
            'stdout' => 'original', 'stderr' => 'source diagnostic', 'exit' => 3,
            'ranked' => ['stdout' => 'ranked', 'stderr' => 'ranked diagnostic', 'exit' => 4],
            'physical' => ['stdout' => 'physical'],
        ];
        $root = SyntheticTree::create($tree);
        try {
            foreach (['' => ['original', 'source diagnostic', 3], 'ranked' => ['ranked', 'ranked diagnostic', 4], 'physical' => ['physical', 'source diagnostic', 3]] as $slot => [$stdout, $stderr, $exit]) {
                $environment = ['QMX_GATE_INVOCATION' => 'case:alpha|format:json'];
                if ($slot !== '') {
                    $environment['QMX_GATE_CAPTURE'] = $slot;
                }
                $capture = Process::run([\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'json'], $root, environmentAdditions: $environment);
                self::assertSame(['stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit], $capture);
            }
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itKeepsGeneratedSummaryRowsWhenReusingAnAnswerAsAnOverride(): void
    {
        $tree = SyntheticTree::clean();
        $summary = SyntheticTree::caseAnswers('alpha', $tree['findings']['alpha'], false, [])['case:alpha|format:summary'];
        $tree['candidateAnswers']['case:alpha|format:summary'] = $summary;
        $root = SyntheticTree::create($tree);
        try {
            $capture = Process::run(
                [\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'summary'],
                $root,
                environmentAdditions: ['QMX_GATE_INVOCATION' => 'case:alpha|format:summary'],
            );
            self::assertSame(0, $capture['exit']);
            self::assertSame("Analysis complete\n\nTop issues by impact\n" . implode('', $summary['summaryIssues'] ?? []), $capture['stdout']);
            self::assertSame(1, preg_match_all('/^  [0-9]+\. \[/m', $capture['stdout']));
            $report = new GateReport();
            (new Gate(Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root), $report))->compare();
            self::assertSame(GateReport::VERDICT_GREEN, $report->verdict(), $report->render());
        } finally {
            SyntheticTree::remove($root);
        }

        $tree['candidateAnswers']['case:alpha|format:summary'] = ['stdout' => "Explicit summary.\n"];
        $root = SyntheticTree::create($tree);
        try {
            $capture = Process::run(
                [\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'summary'],
                $root,
                environmentAdditions: ['QMX_GATE_INVOCATION' => 'case:alpha|format:summary'],
            );
            self::assertSame(0, $capture['exit']);
            self::assertSame("Explicit summary.\n", $capture['stdout']);
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itPreservesExplicitJsonBytesWhileSlicingOnlyTheRawTopList(): void
    {
        $source = <<<'JSON'
            { "before": {"number":1e+02,"text":"escaped \" quote ] and \\ slash"},
              "topIssues" : [
                {"impactScore":10.5,"nested":{"values":[1,{"text":"closing ] bracket"}]}},
                {"impactScore":2.000}
              ], "violations":[{},{}], "violationsMeta":{"total":2,"shown":2,"truncated":false}, "after":-0.00 }

            JSON;
        $ranked = str_replace('10.5,', '10.50,', $source);
        $slice = static fn(string $text): string => str_replace(
            ",\n    {\"impactScore\":2.000}",
            '',
            $text,
        );
        $tree = SyntheticTree::clean();
        $tree['candidateAnswers']['case:alpha|format:json'] = ['stdout' => $source, 'ranked' => ['stdout' => $ranked], 'physical' => ['stdout' => $ranked]];
        $tree['candidateAnswers']['case:alpha|check:output'] = ['file' => $ranked];
        $root = SyntheticTree::create($tree);
        try {
            $base = [\PHP_BINARY, $root . '/bin/qmx', 'check', '-f', 'json'];
            $environment = ['QMX_GATE_INVOCATION' => 'case:alpha|format:json'];
            self::assertSame($source, Process::run([...$base, '--top=3', '--detail=1'], $root, environmentAdditions: $environment)['stdout']);
            self::assertSame($slice($source), Process::run([...$base, '--top=1', '--detail=1'], $root, environmentAdditions: $environment)['stdout']);
            foreach (['ranked', 'physical'] as $slot) {
                $private = [...$environment, 'QMX_GATE_CAPTURE' => $slot];
                self::assertSame($ranked, Process::run([...$base, '--top=3'], $root, environmentAdditions: $private)['stdout']);
                self::assertSame($slice($ranked), Process::run([...$base, '--top=1'], $root, environmentAdditions: $private)['stdout']);
            }
            $output = $root . '/raw-output.json';
            $written = Process::run([...$base, '--top=1', '--detail=1', '--output=' . $output], $root, environmentAdditions: ['QMX_GATE_INVOCATION' => 'case:alpha|check:output']);
            self::assertSame(0, $written['exit']);
            self::assertSame($slice($ranked), Fs::read($output));
            $zero = Process::run([...$base, '--top=0'], $root, environmentAdditions: $environment)['stdout'];
            $start = strpos($source, "[\n");
            self::assertIsInt($start);
            $end = strpos($source, '], "violations"', $start);
            self::assertIsInt($end);
            self::assertSame(substr_replace($source, '[]', $start, $end - $start + 1), $zero);
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itKeepsBreachAnnotationsAndRawStructuredMessagesInTheirPublishedViews(): void
    {
        $tree = SyntheticTree::clean();
        foreach ([
            [['shape' => 'magnitude', 'describe' => '1', 'count' => 1], \PHP_INT_MAX, 'worsened: accepted at 1, now ' . \PHP_INT_MAX],
            [['shape' => 'occurrence', 'describe' => '1 occurrence', 'count' => 1, 'currentCount' => 2], 3, 'worsened: accepted at 1 occurrence, now 2'],
        ] as [$accepted, $value, $fragment]) {
            $finding = SyntheticTree::finding($tree['tuple'], 'replay.alpha', 'declaration:callable:Replay\\Alpha::run@src/Alpha.php');
            $finding = array_replace($finding, ['message' => 'Message', 'recommendation' => 'Advice', 'acceptedLevel' => $accepted, 'baselineVerdict' => 'worsened', 'metricValue' => $value, 'severity' => 'info']);
            $answers = SyntheticTree::caseAnswers('alpha', [$finding], false, []);
            $sarif = json_decode(self::publication($answers, 'format:sarif'), true, flags: \JSON_THROW_ON_ERROR);
            $gitlab = json_decode(self::publication($answers, 'format:gitlab'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('Message (' . $fragment . ')', $sarif['runs'][0]['results'][0]['message']['text']);
            self::assertSame('note', $sarif['runs'][0]['results'][0]['level']);
            self::assertSame('Message (' . $fragment . ')', $gitlab[0]['description']);
            self::assertSame('info', $gitlab[0]['severity']);
            self::assertStringContainsString('message="Message (' . $fragment . ')"', self::publication($answers, 'format:checkstyle'));
            self::assertStringContainsString('::Message (' . $fragment . ')', self::publication($answers, 'format:github'));
            self::assertStringContainsString(
                "    Message  [replay.alpha]\n    Recommendation: Advice\n    " . $fragment . "\n",
                self::publication($answers, 'format:text-detail'),
            );
            self::assertSame(1, preg_match('~<script type="application/json" id="report-data">(.*?)</script>~s', self::publication($answers, 'format:html'), $matches));
            $html = json_decode($matches[1], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('Message', $html['violations'][0]['message']);
        }
    }

    #[Test]
    public function itRequiresAnExplicitVerdictAndUsesTheMeasuredOccurrenceCount(): void
    {
        $record = [
            'message' => 'Message',
            'acceptedLevel' => ['shape' => 'occurrence', 'describe' => '1 occurrence', 'count' => 1],
            'baselineVerdict' => null,
        ];
        self::assertSame('Message', SyntheticTree::message($record));
        self::assertNull(SyntheticTree::baselineText($record));
        $record['baselineVerdict'] = 'no-entry';
        self::assertSame('Message', SyntheticTree::message($record));
        self::assertSame('not in the baseline', SyntheticTree::baselineText($record));
        $record['baselineVerdict'] = 'not-compared';
        $record['baselineReason'] = 'analysis-incomplete';
        self::assertSame('Message (not compared: analysis-incomplete)', SyntheticTree::message($record));
        $record['baselineVerdict'] = 'worsened';
        $this->expectException(GateError::class);
        $this->expectExceptionMessage('currentCount');
        SyntheticTree::message($record);
    }

    #[Test]
    public function itOmitsDetailedCaptionsForNamespaceAndFileSymbolsWithExactCallableSubjects(): void
    {
        $tree = SyntheticTree::clean();
        foreach (['ns:Replay\\Package', 'declaration:callable:Replay\\Alpha::run@src/Alpha.php'] as $subject) {
            $finding = SyntheticTree::finding($tree['tuple'], 'replay.alpha', $subject);
            $finding['symbol'] = str_starts_with($subject, 'ns:') ? 'Replay\\Package' : $finding['file'];
            $answers = SyntheticTree::caseAnswers('alpha', [$finding], false, []);
            $text = self::publication($answers, 'format:text-detail');
            self::assertStringContainsString('  ERROR ' . $finding['file'] . ':' . $finding['line'] . "\n    ", $text);
            self::assertStringNotContainsString('  ' . $finding['symbol'] . "\n", $text);
        }
    }

    #[Test]
    public function itRetainsFilelessFindingsOnlyOnFormatsThatPublishThem(): void
    {
        $tree = SyntheticTree::clean();
        $located = $tree['findings']['alpha'][0];
        $fileless = array_replace($located, ['file' => null, 'line' => null, 'subject' => 'project:', 'symbol' => '', 'namespace' => null, 'namespaces' => []]);
        $answers = SyntheticTree::caseAnswers('alpha', [$located, $fileless], false, []);
        $json = json_decode(self::publication($answers, 'format:json'), true, flags: \JSON_THROW_ON_ERROR);
        $sarif = json_decode(self::publication($answers, 'format:sarif'), true, flags: \JSON_THROW_ON_ERROR);
        $gitlab = json_decode(self::publication($answers, 'format:gitlab'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(2, $json['violations']);
        self::assertCount(2, $sarif['runs'][0]['results']);
        self::assertArrayNotHasKey('locations', $sarif['runs'][0]['results'][1]);
        self::assertCount(1, $gitlab);
        self::assertSame($located['file'], $gitlab[0]['location']['path']);
        self::assertStringNotContainsString('_project', self::publication($answers, 'format:gitlab'));
        self::assertSame(1, substr_count(self::publication($answers, 'format:checkstyle'), '<file name='));
        self::assertStringNotContainsString('<file name="">', self::publication($answers, 'format:checkstyle'));
    }

    #[Test]
    public function itPreservesNamespaceMembershipsInJsonHtmlAndRankedRecords(): void
    {
        $tree = SyntheticTree::clean();
        $findings = [];
        foreach ([['', ['']], ['Replay', ['Replay']], [null, ['Replay\\A', 'Replay\\B']], [null, []]] as $index => [$namespace, $namespaces]) {
            $findings[] = array_replace($tree['findings']['alpha'][0], ['subject' => 'file:src/Member' . $index . '.php', 'namespace' => $namespace, 'namespaces' => $namespaces]);
        }
        $answers = SyntheticTree::caseAnswers('alpha', $findings, false, []);
        $json = json_decode(self::publication($answers, 'format:json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($findings, \QmxFindingGate\ReportRecords::extract('json', self::publication($answers, 'format:json'), \QmxFindingGate\ReportRecords::SCHEMAS['json']));
        self::assertSame(1, preg_match('~<script type="application/json" id="report-data">(.*?)</script>~s', self::publication($answers, 'format:html'), $matches));
        $html = json_decode($matches[1], true, flags: \JSON_THROW_ON_ERROR);
        foreach ([$json['violations'], $json['topIssues'], $html['violations']] as $records) {
            self::assertSame(['', 'Replay', null, null], array_column($records, 'namespace'));
            self::assertSame([[''], ['Replay'], ['Replay\\A', 'Replay\\B'], []], array_column($records, 'namespaces'));
        }
        foreach ($json['topIssues'] as $index => $issue) {
            self::assertSame($findings[$index], array_intersect_key($issue, array_flip(\QmxFindingGate\ReportRecords::SCHEMAS['json'])));
        }
    }

    /** @param array<string,array{stdout?:string}> $answers */
    private static function publication(array $answers, string $surface): string
    {
        self::assertArrayHasKey('case:alpha|' . $surface, $answers);
        $answer = $answers['case:alpha|' . $surface];
        self::assertArrayHasKey('stdout', $answer);

        return $answer['stdout'];
    }

    /** @return array<string, string> */
    private static function gitConfigurationEnvironment(): array
    {
        $environment = getenv();
        self::assertIsArray($environment);

        return array_filter(
            $environment,
            static fn(string $name): bool => $name === 'GIT_CONFIG_COUNT'
                || str_starts_with($name, 'GIT_CONFIG_KEY_')
                || str_starts_with($name, 'GIT_CONFIG_VALUE_'),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /** @param array<string, string> $replacement */
    private static function replaceGitConfigurationEnvironment(array $replacement): void
    {
        foreach (array_keys(self::gitConfigurationEnvironment()) as $name) {
            self::assertTrue(putenv($name));
        }
        foreach ($replacement as $name => $value) {
            self::assertTrue(putenv($name . '=' . $value));
        }
    }

}
