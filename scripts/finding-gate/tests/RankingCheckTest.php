<?php

declare(strict_types=1);

namespace QmxFindingGate\Tests;

use PHPUnit\Framework\Attributes\{DataProvider, Group, Test, TestWith};
use PHPUnit\Framework\TestCase;
use QmxFindingGate\{BaselineEligibility, DeclaredFields, DeclaredRecords, DeclaredValues, FailureClass, Fs, GateError, GateModes, GateReport, Options, RankingSchema, ReportRecords, SyntheticTree, Tsv, ValueCheck};
use ReflectionMethod;

/** @phpstan-import-type Specification from SyntheticTree */
final class RankingCheckTest extends TestCase
{
    private const CURRENT = 'src/Reporting/Publication/Structured/FindingRecord.php';
    private const PREVIOUS = 'src/Reporting/FindingPublication/FindingRecord.php';

    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__) . '/classes.php';
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itChecksHealthyFullRankingAndZeroSlicesThroughThePublicGate(): void
    {
        foreach ([[], ['--top=0']] as $args) {
            $tree = SyntheticTree::clean();
            $tree['declarations']['cases/alpha/case.json'] = self::definition($args);
            $report = $this->reportFor($tree, public: true);
            self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());
        }
    }

    #[Test]
    public function itTransportsMalformedBaselineGroupsWithoutLicensingTheirIdentity(): void
    {
        $valid = self::records(1)[0];
        $missingEdge = $valid;
        unset($missingEdge['edge']);
        $missingEdge['metricValue'] = null;
        $malformedEdge = $valid;
        $malformedEdge['edge'] = ['target' => ''];
        $malformedEdge['metricValue'] = 3;

        $validKey = ReportRecords::identity('json', $valid);
        $groups = BaselineEligibility::groups([$valid, $valid, $missingEdge, $malformedEdge]);
        self::assertSame([$valid['metricValue'], $valid['metricValue']], $groups[$validKey]);
        self::assertCount(3, $groups);
        foreach (array_diff(array_keys($groups), [$validKey]) as $key) {
            $transport = json_decode($key, true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame($valid['channel'], $transport['channel']);
            self::assertArrayHasKey('invalidTransport', $transport);
        }
        self::assertSame(2, array_sum(array_map('count', array_filter($groups, static fn(string $key): bool => $key !== $validKey, \ARRAY_FILTER_USE_KEY))));

        $decisions = array_fill_keys(array_keys($groups), true);
        $eligibility = new BaselineEligibility();
        $eligibility->supply('candidate', ['case:alpha|format:json' => $decisions]);
        self::assertTrue($eligibility->eligible('candidate', 'case:alpha|format:json', $valid));
        foreach ([$missingEdge, $malformedEdge] as $record) {
            try {
                $eligibility->eligible('candidate', 'case:alpha|format:json', $record);
                self::fail('Malformed records cannot use transport decisions as valid eligibility.');
            } catch (GateError $error) {
                self::assertStringContainsString('record', $error->getMessage());
            }
        }
        foreach ([array_diff_key($missingEdge, ['channel' => true]), array_replace($missingEdge, ['metricValue' => 'invalid'])] as $record) {
            try {
                BaselineEligibility::groups([$record]);
                self::fail('Unusable transport input must be refused.');
            } catch (GateError $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        try {
            (new BaselineEligibility())->eligible('candidate', 'case:alpha|format:json', $valid);
            self::fail('A missing source decision must be refused.');
        } catch (GateError $error) {
            self::assertStringContainsString('no product eligibility decision', $error->getMessage());
        }

        $tree = SyntheticTree::clean();
        $tree['candidateFindings']['alpha'] = [$missingEdge];
        $report = $this->reportFor($tree, public: true);
        self::assertContains(FailureClass::RECORD_PROJECTION_MISMATCH, $report->failureClasses(), $report->render());
        self::assertNotContains('candidate-1', array_column($report->raised(), 'scope'), $report->render());
        self::assertContains('candidate / case:alpha|format:json', array_column($report->raised(), 'scope'), $report->render());
    }

    #[Test]
    public function itNormalizesOnlyTheClockInInternalCaptureWarnings(): void
    {
        $records = self::records(1);
        $tree = self::rankedTree($records, self::issues($records, [10]), 1);
        $answer = self::answer($tree, 'case:alpha|format:json');
        $answer['stderr'] = "[23:59:59] [WARNING] The parent is outside the analysed path.\n";
        $answer['ranked']['stderr'] = "[00:00:00] [WARNING] The parent is outside the analysed path.\n";
        $tree['answers']['case:alpha|format:json'] = $answer;
        $report = $this->reportFor($tree);
        self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());

        $answer['ranked']['stderr'] = "[00:00:00] [WARNING] A different parent is outside the analysed path.\n";
        $tree['answers']['case:alpha|format:json'] = $answer;
        $report = $this->reportFor($tree);
        self::assertContains(FailureClass::RANKING_PROJECTION_MISMATCH, $report->failureClasses(), $report->render());
    }

    #[Test]
    public function itPreservesRawRankedNumberSpellingsBeforeAnyNormalization(): void
    {
        self::assertSame(['{"impactScore":10.50}', '{"impactScore":2}'], ReportRecords::rawRecords('{"topIssues":[{"impactScore":10.50},{"impactScore":2}]}', 'topIssues'));
        $record = self::records(1)[0];
        $tree = self::rankedTree([$record], [self::issue($record, 1, 10.5)], 1);
        $answer = self::answer($tree, 'case:alpha|format:json');
        $answer['ranked']['stdout'] = str_replace('10.5', '10.50', $answer['ranked']['stdout']);
        $tree['candidateAnswers']['case:alpha|format:json'] = $answer;
        $report = $this->reportFor($tree);
        self::assertContains(FailureClass::RANKING_PROJECTION_MISMATCH, $report->failureClasses(), $report->render());
        self::assertNotSame([], array_filter($report->raised(), static fn(array $failure): bool => str_contains($failure['detail'], 'raw prefix')), $report->render());
    }

    #[Test]
    public function itDistinguishesRawRankingAssociationsAfterSameSideValidation(): void
    {
        $records = self::records(3);
        $visible = $records[0];
        $a = $records[1];
        $b = $a;
        $b['metricValue'] = 7;
        $physicalA = str_replace('"techDebtMinutes":15', '"techDebtMinutes":15.000000000000000001', ValueCheck::value($a));
        $physicalB = str_replace('"techDebtMinutes":15', '"techDebtMinutes":15.000000000000000002', ValueCheck::value($b));
        $firstIssue = ValueCheck::value(self::issue($visible, 1, 30));
        $issueA = str_replace(['"impactScore":20', '"debtMinutes":15', '"techDebtMinutes":15'], ['"impactScore":20.000000000000000001', '"debtMinutes":15.000000000000000001', '"techDebtMinutes":15.000000000000000001'], ValueCheck::value(self::issue($a, 2, 20)));
        $issueB = str_replace(['"impactScore":20', '"debtMinutes":15', '"techDebtMinutes":15'], ['"impactScore":20.000000000000000002', '"debtMinutes":15.000000000000000002', '"techDebtMinutes":15.000000000000000002'], ValueCheck::value(self::issue($b, 3, 20)));
        $changedA = str_replace('"impactScore":20.000000000000000001', '"impactScore":20.000000000000000002', $issueA);
        $changedB = str_replace('"impactScore":20.000000000000000002', '"impactScore":20.000000000000000001', $issueB);
        $document = static fn(array $physical, array $ranking, bool $truncated): string => '{"violations":[' . implode(',', $physical) . '],"topIssues":[' . implode(',', $ranking) . '],"violationsMeta":' . ValueCheck::value([
            'total' => 3, 'shown' => \count($physical), 'limit' => $truncated ? 1 : null, 'truncated' => $truncated, 'byRule' => ['replay.alpha' => 3],
        ]) . '}';
        $firstPhysical = ValueCheck::value($visible);
        $published = $document([$firstPhysical], [$firstIssue], true);
        $referenceRanked = $document([$firstPhysical], [$firstIssue, $issueA, $issueB], true);
        $candidateRanked = $document([$firstPhysical], [$firstIssue, $changedA, $changedB], true);
        $referencePhysical = $document([$firstPhysical, $physicalA, $physicalB], [$firstIssue, $issueA, $issueB], false);
        $candidatePhysical = $document([$firstPhysical, $physicalB, $physicalA], [$firstIssue, $changedA, $changedB], false);
        $tree = self::rankedTree([$visible, $a, $b], self::issues([$visible, $a, $b], [30, 20, 20]), 1, 1);
        $root = SyntheticTree::fixture($tree);
        try {
            $vocabulary = \QmxFindingGate\MetricVocabulary::ofTree($root);
            $maps = \QmxFindingGate\RenameMaps::load($root . '/finding-gate/maps', $vocabulary);
            $run = new \QmxFindingGate\RunContext(
                Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root),
                new GateReport(),
                \QmxFindingGate\Corpus::load($root),
                $maps,
                \QmxFindingGate\ChannelSplit::of($maps),
                $vocabulary,
                \QmxFindingGate\Normalization::fromRules([]),
                \QmxFindingGate\Declarations::load($root),
                $root,
            );
            $run->supplyPublicationTree('candidate', $root);
            $run->publicationForms->supply('candidate', ['case:alpha|format:json' => $published]);
            $run->publicationForms->supply('reference', ['case:alpha|format:json' => $published]);
            try {
                (new ReflectionMethod(\QmxFindingGate\RankingCheck::class, 'fields'))->invoke(\QmxFindingGate\RankingCheck::create($run), 'candidate', 'case:alpha|format:json');
                self::fail('A missing reference publication tree was accepted.');
            } catch (GateError $error) {
                self::assertSame('The ranking publication source tree is missing for reference.', $error->getMessage());
            }
            $run->supplyPublicationTree('reference', $root);
            $artifacts = [
                'case:alpha|format:json' => $published,
                'case:alpha|exit:format:json' => '2',
                'case:alpha|stderr:format:json' => '',
                'case:alpha|format:summary' => $tree['answers']['case:alpha|format:summary']['stdout'] ?? '',
            ];
            $captures = [];
            foreach (['candidate' => [$candidateRanked, $candidatePhysical], 'reference' => [$referenceRanked, $referencePhysical]] as $side => [$ranked, $physical]) {
                $captures[$side] = new \QmxFindingGate\CaptureResult($artifacts, ['case:alpha|format:json' => [
                    'ranked' => ['stdout' => $ranked, 'stderr' => '', 'exit' => 2],
                    'physical' => ['stdout' => $physical, 'stderr' => '', 'exit' => 2],
                ]]);
                $run->rankings->supply($side, $captures[$side]->rankings);
                \QmxFindingGate\RankingCheck::create($run)->observe($side, $run->corpus->cases[0], 'format:json', \QmxFindingGate\ReportRecords::decode($published)['violations'], $artifacts);
            }
            if (!isset($captures['candidate'], $captures['reference'])) {
                throw new GateError('The precision fixture requires both sides.');
            }
            $copy = $run->withCandidateCapture($captures['candidate']);
            self::assertSame($root, $copy->publicationTree('candidate'));
            self::assertSame($root, $copy->publicationTree('reference'));
            self::assertSame([], $run->report->failureClasses(), $run->report->render());
            self::assertNotSame($candidateRanked, $referenceRanked);
            [$candidate, $reference] = \QmxFindingGate\ExactSurfaceAuthority::pair(
                new \QmxFindingGate\SurfacePair('case:alpha|format:json', 'format:json', $published, $published),
                $captures,
                $run,
            );
            self::assertNotSame($candidate, $reference);
            $source = 'case:alpha|format:json';
            self::assertTrue(\QmxFindingGate\ExactSurfaceAuthority::rawResidual($source, $captures, $run, \QmxFindingGate\RecordCheck::create($run)));

            $slot = static fn(string $ranked, string $physical): \QmxFindingGate\CaptureResult => new \QmxFindingGate\CaptureResult($artifacts, ['case:alpha|format:json' => [
                'ranked' => ['stdout' => $ranked, 'stderr' => '', 'exit' => 2],
                'physical' => ['stdout' => $physical, 'stderr' => '', 'exit' => 2],
            ]]);
            $permutedPhysical = $document([$firstPhysical, $physicalA, $physicalB], [$firstIssue, $changedA, $changedB], false);
            self::assertFalse(\QmxFindingGate\ExactSurfaceAuthority::rawResidual($source, [
                'candidate' => $captures['candidate'],
                'reference' => $slot($candidateRanked, $permutedPhysical),
            ], $run, \QmxFindingGate\RecordCheck::create($run)));
            \QmxFindingGate\RankingCheck::create($run)->checkRepeatedCaptures($captures['candidate'], $slot($candidateRanked, $permutedPhysical));
            self::assertSame([], $run->report->failureClasses(), $run->report->render());
            $run->publicationForms->supply('reference', [$source => '{"error":"Whole peer","exit_code":1}']);
            self::assertFalse($run->publicationForms->recordsPair($source));
            $rawDrift = str_replace('"impactScore":20.000000000000000002', '"impactScore":20.000000000000000003', $candidateRanked);
            self::assertNotSame($candidateRanked, $rawDrift);
            self::assertSame(json_decode($candidateRanked, true, 512, \JSON_THROW_ON_ERROR), json_decode($rawDrift, true, 512, \JSON_THROW_ON_ERROR));
            \QmxFindingGate\RankingCheck::create($run)->checkRepeatedCaptures($captures['candidate'], $slot($rawDrift, $candidatePhysical));
            self::assertContains(FailureClass::NONDETERMINISM_UNDECLARED, $run->report->failureClasses(), $run->report->render());
        } finally {
            SyntheticTree::remove($root);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function repeatedCaptureChanges(): iterable
    {
        foreach (['impactScore', 'coupling.class-rank-share', 'threshold'] as $field) {
            yield $field => [$field];
        }
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    #[DataProvider('repeatedCaptureChanges')]
    public function itRefusesHiddenValueDriftInTheSecondCandidateCapture(string $field): void
    {
        $records = self::records(2);
        $shown = $field === 'threshold' ? 1 : null;
        $tree = self::rankedTree($records, self::issues($records, [20, 10]), 0, $shown);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--top=0', ...($shown === null ? [] : ['--format-opt=violations=1'])]);
        $report = $this->reportFor($tree, static fn(string $root) => self::plantRepeatedCaptureChange($root, $field), public: true);
        self::assertSame([FailureClass::NONDETERMINISM_UNDECLARED], $report->failureClasses(), $report->render());
        self::assertSame(GateReport::EXIT_RED, $report->exitCode(), $report->render());
        self::assertSame('case:alpha|format:json', $report->raised()[0]['scope']);
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itDoesNotDeriveHiddenRankingDriftBesideAnUnrelatedSurfaceFailure(): void
    {
        $records = self::records(2);
        $tree = self::rankedTree($records, self::issues($records, [20, 10]), 0);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--top=0']);
        $answer = self::answer($tree, 'case:alpha|format:json');
        $ranked = ReportRecords::decode($answer['ranked']['stdout']);
        $ranked['topIssues'][0]['impactScore'] = 21;
        $answer['ranked']['stdout'] = ValueCheck::value($ranked);
        $tree['candidateAnswers']['case:alpha|format:json'] = $answer;
        $tree['candidateAnswers']['case:alpha|format:health'] = ['stdout' => "Changed health publication.\n"];
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Change the declared hidden score.']]);
        $root = SyntheticTree::create($tree);
        try {
            self::plantRepeatedCaptureChange($root, 'impactScore');
            $report = new GateReport();
            $written = (new \QmxFindingGate\Gate(Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root), $report))->deriveDeclarations();
            self::assertSame([], $written);
            self::assertContains(FailureClass::SURFACE_MISMATCH, $report->failureClasses(), $report->render());
            self::assertContains(FailureClass::NONDETERMINISM_UNDECLARED, $report->failureClasses(), $report->render());
            self::assertFileDoesNotExist($root . '/finding-gate/' . DeclaredValues::DERIVED);
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itIgnoresRepeatedRankPositionsAndPrivateLayoutOutsideThePublishedSlice(): void
    {
        $records = self::records(2);
        $tree = self::rankedTree($records, self::issues($records, [10, 10]), 0);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--top=0']);
        $report = $this->reportFor($tree, static fn(string $root) => self::plantRepeatedCaptureChange($root, 'order'), public: true);
        self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itPreservesCompleteRepeatedOccurrenceCountsAcrossCandidatePasses(): void
    {
        [$x, $y] = self::records(2);
        $records = [$x, $x, $y, $y];
        $tree = self::rankedTree($records, self::issues($records, [10, 10, 10, 10]), 0, 1);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--top=0', '--format-opt=violations=1']);
        $baseline = ValueCheck::value(['version' => 13, 'scope' => ['src'], 'entries' => [
            $x['subject'] => [['channel' => $x['channel'], 'magnitudes' => [$x['metricValue'], $x['metricValue']]]],
            $y['subject'] => [['channel' => $y['channel'], 'magnitudes' => [$y['metricValue'], $y['metricValue']]]],
        ]]);
        $tree['answers']['case:alpha|baseline-file'] = ['stdout' => $baseline, 'file' => $baseline];
        $report = $this->reportFor($tree, static fn(string $root) => self::plantRepeatedCaptureChange($root, 'multiplicity'), public: true);
        self::assertSame([FailureClass::NONDETERMINISM_UNDECLARED], $report->failureClasses(), $report->render());
        self::assertSame('case:alpha|format:json', $report->raised()[0]['scope']);
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itRefusesFifthPassHiddenRankingDriftWithoutWritingNormalization(): void
    {
        $records = self::records(2);
        $tree = self::rankedTree($records, self::issues($records, [20, 10]), 0);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--top=0']);
        $root = SyntheticTree::create($tree);
        try {
            self::plantRepeatedCaptureChange($root, 'impactScore', 5);
            $path = $root . '/finding-gate/normalization.tsv';
            $before = Fs::read($path);
            $report = new GateReport();
            ob_start();
            try {
                $exit = GateModes::run(Options::parse(['gate', '--candidate=' . $root, '--derive-normalization'], $root), $report);
            } finally {
                ob_end_clean();
            }
            self::assertSame(GateModes::MEASUREMENT_FAILED, $exit, $report->render());
            self::assertSame([FailureClass::NONDETERMINISM_UNDECLARED], $report->failureClasses(), $report->render());
            self::assertSame('case:alpha|format:json', $report->raised()[0]['scope']);
            self::assertSame('5', Fs::read($root . '/replay/ranking-pass-count'));
            self::assertSame($before, Fs::read($path));
        } finally {
            SyntheticTree::remove($root);
        }
    }

    private static function installSpread(string $root, string $file): string
    {
        $path = '/src/Reporting/Formatter/Json/';
        foreach (['JsonFindingSection.php', 'JsonFormatter.php'] as $name) {
            Fs::write($root . $path . $name, Fs::read(\dirname(__DIR__, 3) . $path . $name));
        }
        $tuple = $root . '/finding-gate/equivalence-tuple.tsv';
        Fs::write($tuple, str_replace(self::CURRENT, $file, Fs::read($tuple)));
        Fs::write($root . '/' . self::PREVIOUS, Fs::read($root . '/' . self::CURRENT));

        return $root . '/' . $file;
    }

    #[Test]
    #[TestWith([self::CURRENT])]
    #[TestWith([self::PREVIOUS])]
    public function itDerivesTheRankedSpreadFromItsOwnPhysicalPublisherAndRejectsCollisions(string $file): void
    {
        self::assertSame(RankingSchema::FIELDS, RankingSchema::derive(\dirname(__DIR__, 3))->fields);
        $root = SyntheticTree::fixture(SyntheticTree::clean());
        try {
            $publisher = self::installSpread($root, $file);
            Fs::write($publisher, str_replace("'view' => null,", "'other' => null,", Fs::read($publisher)));
            self::assertContains('other', RankingSchema::derive($root)->fields);
            self::assertSame($file === self::CURRENT, \in_array('other', \QmxFindingGate\EquivalenceTuple::derive($root)->fields, true));
            Fs::write($publisher, str_replace("'other' => null,", "'rank' => null,", Fs::read($publisher)));
            $this->expectException(GateError::class);
            $this->expectExceptionMessage('duplicate field');
            RankingSchema::derive($root);
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    #[TestWith(['missing', 'Cannot read'])]
    #[TestWith(['mixed', 'one recognized finding publisher'])]
    #[TestWith(['unknown', 'one recognized finding publisher'])]
    #[TestWith(['legacy', 'one recognized finding publisher'])]
    #[TestWith(['empty', 'one recognized finding publisher'])]
    public function itRefusesUnprovenSpreadSourcesEvenWithACurrentPublisher(string $shape, string $message): void
    {
        $root = SyntheticTree::fixture(SyntheticTree::clean());
        try {
            $publisher = self::installSpread($root, self::PREVIOUS);
            $tuple = $root . '/finding-gate/equivalence-tuple.tsv';
            $rows = match ($shape) {
                'mixed' => [['file', self::CURRENT . '::of'], ['line', self::PREVIOUS . '::of']],
                'unknown' => [['file', 'src/Other.php::of']],
                'legacy' => [['file', 'src/Reporting/Formatter/Json/JsonFindingSection.php::formatFinding']],
                'missing' => [['file', self::PREVIOUS . '::of']],
                'empty' => [],
                default => self::fail('Unknown publisher fixture.'),
            };
            Fs::write($tuple, Tsv::render(['field', 'source'], $rows));
            Fs::write($root . '/src/Other.php', Fs::read($publisher));
            if ($shape === 'missing') {
                self::assertTrue(unlink($publisher));
            }
            if ($shape === 'legacy') {
                self::assertSame('legacy', ReportRecords::codecOf($root));
            }
            $this->expectException(GateError::class);
            $this->expectExceptionMessage($message);
            RankingSchema::derive($root);
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itChecksThePreviousSpreadLiteralEvenWhenBothRankingsAreEmpty(): void
    {
        $tree = self::rankedTree([], [], 0);
        $root = SyntheticTree::fixture($tree);
        try {
            self::installSpread($root, self::CURRENT);
            $same = RecordedComparison::reportAt($tree, $root, static function (string $reference): void {
                self::installSpread($reference, self::PREVIOUS);
                self::assertTrue(unlink($reference . '/' . self::CURRENT));
            });
            self::assertSame(GateReport::EXIT_GREEN, $same->exitCode(), $same->render());
            $changed = RecordedComparison::reportAt($tree, $root, static function (string $reference): void {
                $publisher = self::installSpread($reference, self::PREVIOUS);
                Fs::write($publisher, str_replace("'view' => null,", "'other' => null,", Fs::read($publisher)));
            });
            self::assertContains(FailureClass::RANKING_PROJECTION_MISMATCH, $changed->failureClasses(), $changed->render());
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itRefusesUnknownPublisherExpressionsInsteadOfInventingAnEmptySchema(): void
    {
        $root = Fs::temporaryDirectory('ranked-source-schema-');
        try {
            Fs::write($root . '/src/Reporting/Formatter/Json/JsonFormatter.php', '<?php final class JsonFormatter { private function formatTopIssues() { return []; } }');
            $this->expectException(GateError::class);
            RankingSchema::derive($root);
        } finally {
            Fs::removeRecursively($root);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function malformedRankings(): iterable
    {
        foreach (['non-prefix', 'declared-score-non-prefix', 'missing', 'duplicate', 'ascending', 'rank', 'unknown-field', 'exit', 'stderr', 'support-total', 'support-by-rule', 'support-truncated', 'support-original', 'support-ranking', 'support-exit', 'support-stderr', 'support-filter'] as $mutation) {
            yield $mutation => [$mutation];
        }
    }

    #[Test]
    #[DataProvider('malformedRankings')]
    public function itRefusesEachBrokenSideLocalRankingFromRecordedReports(string $mutation): void
    {
        $records = self::records(3);
        $issues = self::issues($records, [30, 20, 10]);
        $complete = \in_array($mutation, ['missing', 'duplicate'], true);
        $tree = self::rankedTree($records, $issues, $complete ? 0 : 2, $complete ? null : 1);
        $key = 'case:alpha|format:json';
        $answer = self::answer($tree, $key);
        $original = ReportRecords::decode($answer['stdout']);
        $full = ReportRecords::decode($answer['ranked']['stdout']);
        $support = $complete ? [] : ReportRecords::decode($answer['physical']['stdout'] ?? throw new GateError('The truncated fixture support is missing.'));
        if (\in_array($mutation, ['non-prefix', 'declared-score-non-prefix'], true)) {
            $original['topIssues'] = [$issues[1], $issues[2]];
            foreach ($original['topIssues'] as $index => &$issue) {
                $issue['rank'] = $index + 1;
            }
            unset($issue);
            if ($mutation === 'declared-score-non-prefix') {
                $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Change an explicitly named score.']]);
            }
        } elseif ($mutation === 'missing') {
            array_pop($full['topIssues']);
        } elseif ($mutation === 'duplicate') {
            $full['topIssues'][2] = array_replace($full['topIssues'][1], ['rank' => 3]);
        } elseif ($mutation === 'ascending') {
            $full['topIssues'][1]['impactScore'] = 40;
        } elseif ($mutation === 'rank') {
            $full['topIssues'][1]['rank'] = 7;
        } elseif ($mutation === 'unknown-field') {
            foreach ($full['topIssues'] as &$issue) {
                $issue['unclassified'] = 7;
            }
            unset($issue);
        } elseif ($mutation === 'support-total') {
            $support['violationsMeta']['total'] = 4;
        } elseif ($mutation === 'support-by-rule') {
            $support['violationsMeta']['byRule'] = ['neighbour' => 3];
        } elseif ($mutation === 'support-truncated') {
            $support['violationsMeta']['truncated'] = true;
        } elseif ($mutation === 'support-original') {
            $support['violations'][0]['threshold'] = 999;
        } elseif ($mutation === 'support-ranking') {
            $support['topIssues'][2]['impactScore'] = 9;
        } elseif ($mutation === 'support-filter') {
            array_pop($support['violations']);
            array_pop($support['topIssues']);
            $support['violationsMeta'] = ['total' => 2, 'shown' => 2, 'truncated' => false, 'byRule' => ['replay.alpha' => 2]];
        }
        $answer['stdout'] = ValueCheck::value($original);
        $answer['ranked']['stdout'] = ValueCheck::value($full);
        if (!$complete) {
            $answer['physical']['stdout'] = ValueCheck::value($support);
        }
        if (\in_array($mutation, ['exit', 'stderr', 'support-exit', 'support-stderr'], true)) {
            $slot = str_starts_with($mutation, 'support-') ? 'physical' : 'ranked';
            $field = str_ends_with($mutation, 'exit') ? 'exit' : 'stderr';
            if ($field === 'exit') {
                $answer[$slot]['exit'] = 2;
            } else {
                $answer[$slot]['stderr'] = 'Unexpected internal warning.';
            }
        }
        $tree['candidateAnswers'][$key] = $answer;
        if ($mutation === 'declared-score-non-prefix') {
            $records = self::records(4);
            $tree = self::rankedTree($records, self::issues($records, [30, 20, 14, 10]), 3);
            $full = self::issues([$records[1], $records[0], $records[2], $records[3]], [20, 15, 14, 10]);
            $slice = array_map(static fn(array $issue, int $index): array => array_replace($issue, ['rank' => $index + 1]), \array_slice($full, 1), [0, 1, 2]);
            $tree['candidateAnswers'][$key] = ['stdout' => self::document($records, $slice), 'ranked' => ['stdout' => self::document($records, $full)]];
            $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Reduce the explicitly declared first score.']]);
            $tree['declarations'][DeclaredValues::DERIVED] = Tsv::render(DeclaredValues::DERIVED_COLUMNS, [['field', 'ranking.impactScore', 'case:alpha|format:json|record:' . ReportRecords::identity('json', $records[0]), '30', '15']]);
        }
        $this->red($tree, FailureClass::RANKING_PROJECTION_MISMATCH);
    }

    #[Test]
    public function itRejectsNamespaceMembershipLossInTheSameSidesRankedCopy(): void
    {
        $records = self::records(1);
        $records[0]['namespace'] = null;
        $records[0]['namespaces'] = ['Replay\\A', 'Replay\\B'];
        $issues = self::issues($records, [30]);
        $tree = self::rankedTree($records, $issues, 1);
        $this->green($tree);
        $issues[0]['namespaces'] = ['Replay\\A'];
        $document = self::document($records, $issues);
        $tree['candidateAnswers']['case:alpha|format:json'] = ['stdout' => $document, 'ranked' => ['stdout' => $document]];
        $tree['candidateAnswers']['case:alpha|check:output'] = ['file' => $document];
        $tree['candidateAnswers']['case:alpha|check:parallel'] = ['stdout' => $document];
        $this->red($tree, FailureClass::RANKING_PROJECTION_MISMATCH);
    }

    #[Test]
    public function itUsesCompletePhysicalAuthorityWhenOriginalCapsHideRankedFindings(): void
    {
        $records = self::records(3);
        $tree = self::rankedTree($records, self::issues($records, [30, 20, 10]), 2, 1);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--detail=1', '--format-opt=violations=1']);
        $this->green($tree);
        foreach (['metricValue', 'threshold', 'subject'] as $field) {
            $mutated = $tree;
            $hidden = $records;
            $hidden[2][$field] = $field === 'subject' ? 'declaration:callable:Replay\\Neighbour::run@src/Neighbour.php' : 7;
            $answer = self::answer($mutated, 'case:alpha|format:json');
            $answer['physical']['stdout'] = self::document($hidden, self::issues($hidden, [30, 20, 10]));
            $mutated['candidateAnswers']['case:alpha|format:json'] = $answer;
            $this->red($mutated, FailureClass::RANKING_PROJECTION_MISMATCH);
        }
    }

    #[Test]
    public function itSelectsExactForAnUnexplainedHiddenPhysicalValue(): void
    {
        $records = self::records(3);
        $issues = self::issues($records, [30, 20, 10]);
        $tree = self::rankedTree($records, $issues, 2, 1);
        $tree['declarations']['cases/alpha/case.json'] = self::definition(['--detail=1', '--format-opt=violations=1']);
        $candidate = $records;
        $candidate[2]['metricValue'] = 7;
        $tree['candidateFindings']['alpha'] = $candidate;
        self::publish($tree, 'candidateAnswers', $candidate, self::issues($candidate, [30, 20, 10]), 2, 1);
        self::assertSame($tree['answers']['case:alpha|format:json']['stdout'] ?? null, $tree['candidateAnswers']['case:alpha|format:json']['stdout'] ?? null);
        $tree['candidateDeclarations'][\QmxFindingGate\DeclaredExactSurfaces::INDEX] = Tsv::render(\QmxFindingGate\DeclaredExactSurfaces::COLUMNS, [
            ['alpha', 'format:json', 'declared-exact-surfaces/json.diff', 'The complete JSON finding authority changes.'],
        ]);
        $tree['candidateDeclarations']['declared-exact-surfaces/json.diff'] = "pending\n";
        $answer = $tree['candidateAnswers']['case:alpha|format:json'];
        if (!isset($answer['physical']['stdout'])) {
            throw new GateError('The raw repeatability fixture requires complete physical output.');
        }
        foreach (['ranked', 'physical'] as $slot) {
            $answer[$slot]['stdout'] = str_replace('"metricValue":7', '"metricValue":7.000000000000000001', $answer[$slot]['stdout'] ?? throw new GateError('The hidden finding fixture requires both full captures.'));
        }
        $tree['candidateAnswers']['case:alpha|format:json'] = $answer;
        $root = SyntheticTree::fixture($tree);
        try {
            [$report, $written] = RecordedComparison::derive($tree, $root);
            self::assertContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $written, $report->render());
            self::assertSame([], array_values(array_filter($report->raised(), static fn(array $failure): bool => $failure['class'] === FailureClass::VALUE_MISMATCH && str_starts_with($failure['scope'], 'case:alpha|format:json'))), $report->render());
            $firstDiff = Fs::read($root . '/finding-gate/' . Tsv::rows($root . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX, \QmxFindingGate\DeclaredExactSurfaces::COLUMNS)[0]['file']);
            [$drift, $blocked] = RecordedComparison::derive($tree, $root, null, static function (\QmxFindingGate\CaptureResult $first): \QmxFindingGate\CaptureResult {
                $rankings = $first->rankings;
                $key = 'case:alpha|format:json';
                $physical = $rankings[$key]['physical'] ?? throw new GateError('The repeated capture requires complete physical output.');
                $physical['stdout'] = str_replace('7.000000000000000001', '7.000000000000000002', $physical['stdout']);
                $rankings[$key]['ranked']['stdout'] = str_replace('7.000000000000000001', '7.000000000000000002', $rankings[$key]['ranked']['stdout']);
                $rankings[$key]['physical'] = $physical;
                return new \QmxFindingGate\CaptureResult($first->artifacts, $rankings, $first->baselineEligibility);
            });
            self::assertContains(FailureClass::NONDETERMINISM_UNDECLARED, $drift->failureClasses(), $drift->render());
            self::assertNotContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $blocked, $drift->render());
            self::assertSame($firstDiff, Fs::read($root . '/finding-gate/' . Tsv::rows($root . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX, \QmxFindingGate\DeclaredExactSurfaces::COLUMNS)[0]['file']));
        } finally {
            SyntheticTree::remove($root);
        }
        $tokenTree = self::rankedTree($records, $issues, 2, 1);
        $tokenTree['declarations']['cases/alpha/case.json'] = self::definition(['--detail=1', '--format-opt=violations=1']);
        $key = 'case:alpha|format:json';
        $replaceHiddenToken = static function (string $text, string $token): string {
            $raw = ReportRecords::rawRecords($text, 'violations')[2];
            $replacement = preg_replace('/("metricValue"\s*:\s*)1(?=[,}])/', '${1}' . $token, $raw, 1, $count);
            if ($replacement === null || $count !== 1 || substr_count($text, $raw) !== 1) {
                throw new GateError('The complete physical fixture has no unique hidden numeric token.');
            }
            return str_replace($raw, $replacement, $text);
        };
        $referenceAnswer = $tokenTree['answers'][$key];
        foreach (['ranked', 'physical'] as $slot) {
            $referenceAnswer[$slot]['stdout'] = ReportRecords::edit($referenceAnswer[$slot]['stdout'] ?? throw new GateError('The hidden numeric fixture requires both full captures.'), [ValueCheck::value(['topIssues', 2, 'metricValue']) => '1.0']);
        }
        $tokenTree['answers'][$key] = $referenceAnswer;
        $referencePhysical = $referenceAnswer['physical']['stdout'] ?? throw new GateError('The reference physical fixture is absent.');
        $tokenTree['answers'][$key]['physical']['stdout'] = $replaceHiddenToken($referencePhysical, '1.00000000000000001');
        $tokenTree['candidateAnswers'][$key] = $referenceAnswer;
        $tokenTree['candidateAnswers'][$key]['physical']['stdout'] = $replaceHiddenToken($referencePhysical, '1.00000000000000002');
        $tokenTree['candidateDeclarations'][\QmxFindingGate\DeclaredExactSurfaces::INDEX] = Tsv::render(\QmxFindingGate\DeclaredExactSurfaces::COLUMNS, [
            ['alpha', 'format:json', 'declared-exact-surfaces/numeric.diff', 'Measure the complete hidden physical publication.'],
        ]);
        $tokenTree['candidateDeclarations']['declared-exact-surfaces/numeric.diff'] = "pending numeric\n";
        $tokenRoot = SyntheticTree::fixture($tokenTree);
        $tokenReference = SyntheticTree::fixture($tokenTree, candidate: false);
        try {
            $vocabulary = \QmxFindingGate\MetricVocabulary::ofTree($tokenRoot);
            $maps = \QmxFindingGate\RenameMaps::load($tokenRoot . '/finding-gate/maps', $vocabulary);
            $run = new \QmxFindingGate\RunContext(
                Options::parse(['gate', '--candidate=' . $tokenRoot, '--reference=HEAD'], $tokenRoot),
                new GateReport(),
                \QmxFindingGate\Corpus::load($tokenRoot),
                $maps,
                \QmxFindingGate\ChannelSplit::of($maps),
                $vocabulary,
                \QmxFindingGate\Normalization::fromRules([]),
                \QmxFindingGate\Declarations::load($tokenRoot),
                $tokenRoot,
            );
            $run->supplyPublicationTree('candidate', $tokenRoot);
            $run->supplyPublicationTree('reference', $tokenReference);
            $capture = new ReflectionMethod(RecordedComparison::class, 'capture');
            $candidateCapture = $capture->invoke(null, $tokenRoot, $run);
            $referenceCapture = $capture->invoke(null, $tokenReference, $run);
            self::assertInstanceOf(\QmxFindingGate\CaptureResult::class, $candidateCapture);
            self::assertInstanceOf(\QmxFindingGate\CaptureResult::class, $referenceCapture);
            foreach ([$candidateCapture, $referenceCapture] as $sideCapture) {
                self::assertArrayHasKey($key, $sideCapture->artifacts);
                self::assertArrayHasKey($key, $sideCapture->rankings);
                self::assertNotNull($sideCapture->rankings[$key]['physical']);
                self::assertSame($referenceAnswer['ranked']['stdout'] ?? null, $sideCapture->rankings[$key]['ranked']['stdout'] ?? null);
            }
            self::assertSame($candidateCapture->artifacts[$key], $referenceCapture->artifacts[$key]);
            $candidateRaw = $candidateCapture->rankings[$key]['physical']['stdout'] ?? throw new GateError('The candidate physical authority is absent.');
            $referenceRaw = $referenceCapture->rankings[$key]['physical']['stdout'] ?? throw new GateError('The reference physical authority is absent.');
            self::assertNotSame($candidateRaw, $referenceRaw);
            self::assertSame(
                ReportRecords::decode($candidateRaw)['violations'][2]['metricValue'],
                ReportRecords::decode($referenceRaw)['violations'][2]['metricValue'],
            );
            [$candidateFrame, $referenceFrame] = \QmxFindingGate\ExactSurfaceAuthority::pair(
                new \QmxFindingGate\SurfacePair($key, 'format:json', $candidateCapture->artifacts[$key], $referenceCapture->artifacts[$key]),
                ['candidate' => $candidateCapture, 'reference' => $referenceCapture],
                $run,
            );
            self::assertNotSame($candidateFrame, $referenceFrame);
            [$tokenReport, $tokenWritten] = RecordedComparison::derive($tokenTree, $tokenRoot);
            $footprint = \QmxFindingGate\ExactSurfaceAuthority::footprint($key, $run);
            self::assertCount(18, $footprint['required']);
            foreach ($footprint['required'] as $source) {
                self::assertTrue($tokenReport->sourceValid($source['side'], $source['key'], $source['role']), ValueCheck::value($source) . ': ' . $tokenReport->render());
            }
            self::assertSame([], $footprint['schemas']);
            self::assertContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $tokenWritten, $tokenReport->render());
            $measuredIndex = Fs::read($tokenRoot . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX);
            $measuredFile = Tsv::rows($tokenRoot . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX, \QmxFindingGate\DeclaredExactSurfaces::COLUMNS)[0]['file'];
            $measuredDiff = Fs::read($tokenRoot . '/finding-gate/' . $measuredFile);
            self::assertNotSame("pending numeric\n", $measuredDiff);
            $tokenTree['candidateDeclarations'][\QmxFindingGate\DeclaredExactSurfaces::INDEX] = $measuredIndex;
            $tokenTree['candidateDeclarations'][$measuredFile] = $measuredDiff;
            $ordinary = RecordedComparison::reportAt($tokenTree, $tokenRoot);
            self::assertSame([], array_values(array_filter($ordinary->raised(), static fn(array $failure): bool => \in_array($failure['class'], [FailureClass::DELTA_STALE, FailureClass::DELTA_MISMATCH], true) && $failure['scope'] === $key)), $ordinary->render());
        } finally {
            SyntheticTree::remove($tokenRoot);
            SyntheticTree::remove($tokenReference);
        }
        $mixed = $tokenTree;
        self::publish($mixed, 'candidateAnswers', $records, self::issues($records, [29, 20, 10]), 2, 1);
        foreach (['ranked', 'physical'] as $slot) {
            $mixed['candidateAnswers'][$key][$slot]['stdout'] = ReportRecords::edit($mixed['candidateAnswers'][$key][$slot]['stdout'] ?? throw new GateError('The mixed numeric fixture requires both full captures.'), [ValueCheck::value(['topIssues', 2, 'metricValue']) => '1.0']);
        }
        $mixed['candidateAnswers'][$key]['physical']['stdout'] = $replaceHiddenToken(
            $mixed['candidateAnswers'][$key]['physical']['stdout'],
            '1.00000000000000002',
        );
        $mixed['candidateDeclarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Measure the first ranked score.']]);
        $mixed['candidateDeclarations']['declared-exact-surfaces/numeric.diff'] = "pending mixed\n";
        $mixedRoot = SyntheticTree::fixture($mixed);
        try {
            [$mixedReport, $mixedWritten] = RecordedComparison::derive($mixed, $mixedRoot);
            self::assertContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $mixedWritten, $mixedReport->render());
            self::assertContains(FailureClass::VALUE_STALE, $mixedReport->failureClasses(), $mixedReport->render());
            $mixedIndex = Fs::read($mixedRoot . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX);
            $mixedFile = Tsv::rows($mixedRoot . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX, \QmxFindingGate\DeclaredExactSurfaces::COLUMNS)[0]['file'];
            $mixedDiff = Fs::read($mixedRoot . '/finding-gate/' . $mixedFile);
            self::assertNotSame("pending mixed\n", $mixedDiff);
            unset($mixed['candidateDeclarations'][DeclaredValues::INDEX]);
            $mixed['candidateDeclarations'][\QmxFindingGate\DeclaredExactSurfaces::INDEX] = $mixedIndex;
            $mixed['candidateDeclarations'][$mixedFile] = $mixedDiff;
            $matched = RecordedComparison::report($mixed);
            self::assertNotContains(FailureClass::VALUE_STALE, $matched->failureClasses(), $matched->render());
            self::assertSame([], array_values(array_filter($matched->raised(), static fn(array $failure): bool => \in_array($failure['class'], [FailureClass::DELTA_STALE, FailureClass::DELTA_MISMATCH], true) && $failure['scope'] === $key)), $matched->render());
        } finally {
            SyntheticTree::remove($mixedRoot);
        }
        foreach (['check:parallel', 'format:checkstyle'] as $surface) {
            $alias = $tree;
            if ($surface === 'check:parallel') {
                for ($index = 0; $index < 101; ++$index) {
                    $alias['declarations']['cases/alpha/src/Shard' . $index . '.php'] = "<?php\n";
                }
            }
            $key = 'case:alpha|' . $surface;
            self::assertSame($alias['answers'][$key] ?? null, $alias['candidateAnswers'][$key] ?? $alias['answers'][$key] ?? null);
            $alias['candidateDeclarations'][\QmxFindingGate\DeclaredExactSurfaces::INDEX] = Tsv::render(\QmxFindingGate\DeclaredExactSurfaces::COLUMNS, [
                ['alpha', $surface, 'declared-exact-surfaces/alias.diff', 'The complete projected finding authority changes.'],
            ]);
            $alias['candidateDeclarations']['declared-exact-surfaces/alias.diff'] = "pending\n";
            $aliasRoot = SyntheticTree::fixture($alias);
            try {
                $observed = null;
                [$aliasReport, $aliasWritten] = RecordedComparison::derive(
                    $alias,
                    $aliasRoot,
                    null,
                    static function (\QmxFindingGate\CaptureResult $first) use (&$observed): \QmxFindingGate\CaptureResult {
                        $observed = $first;
                        return $first;
                    },
                );
                self::assertInstanceOf(\QmxFindingGate\CaptureResult::class, $observed);
                self::assertArrayHasKey($key, $observed->artifacts);
                $candidateAnswers = json_decode(Fs::read($aliasRoot . '/replay/answers.json'), true, 512, \JSON_THROW_ON_ERROR);
                self::assertSame($candidateAnswers[$key]['stdout'], $observed->artifacts[$key]);
                $referenceRoot = SyntheticTree::fixture($alias, candidate: false);
                try {
                    $referenceAnswers = json_decode(Fs::read($referenceRoot . '/replay/answers.json'), true, 512, \JSON_THROW_ON_ERROR);
                    self::assertSame($referenceAnswers[$key]['stdout'], $observed->artifacts[$key]);
                } finally {
                    SyntheticTree::remove($referenceRoot);
                }
                self::assertArrayHasKey('case:alpha|format:json', $observed->artifacts);
                $candidateVisible = $alias['candidateAnswers']['case:alpha|format:json']['stdout']
                    ?? throw new GateError('The candidate JSON publication is absent.');
                self::assertSame(
                    $candidateVisible,
                    $observed->artifacts['case:alpha|format:json'],
                );
                $referencePhysical = $alias['answers']['case:alpha|format:json']['physical']['stdout']
                    ?? throw new GateError('The reference physical authority is absent.');
                $actualPhysical = $observed->rankings['case:alpha|format:json']['physical']['stdout']
                    ?? throw new GateError('The candidate physical authority is absent.');
                self::assertNotSame(
                    $referencePhysical,
                    $actualPhysical,
                );
                if ($surface === 'check:parallel') {
                    self::assertContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $aliasWritten, $aliasReport->render());
                    self::assertNotSame("pending\n", Fs::read($aliasRoot . '/finding-gate/' . Tsv::rows($aliasRoot . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX, \QmxFindingGate\DeclaredExactSurfaces::COLUMNS)[0]['file']));
                } else {
                    self::assertNotContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $aliasWritten);
                    self::assertContains(FailureClass::DELTA_STALE, RecordedComparison::reportAt($alias, $aliasRoot)->failureClasses());
                    self::assertSame("pending\n", Fs::read($aliasRoot . '/finding-gate/declared-exact-surfaces/alias.diff'));
                }
            } finally {
                SyntheticTree::remove($aliasRoot);
            }
        }
    }

    #[Test]
    public function itDerivesFreshRankingValueBeforeConsideringAnExactJsonSurface(): void
    {
        $records = self::records(1);
        $tree = self::rankedTree($records, self::issues($records, [45]), 1, 1);
        self::publish($tree, 'candidateAnswers', $records, self::issues($records, [44]), 1, 1);
        $tree['candidateDeclarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [
            ['field', 'ranking.impactScore', '*', 'The ranking score changes.'],
        ]);
        $root = SyntheticTree::fixture($tree);
        try {
            self::assertFileDoesNotExist($root . '/finding-gate/' . DeclaredValues::DERIVED);
            [$semantic, $semanticWritten] = RecordedComparison::derive($tree, $root);
            self::assertSame([], $semantic->failureClasses(), $semantic->render());
            self::assertContains(DeclaredValues::DERIVED, $semanticWritten);
            $measured = Fs::read($root . '/finding-gate/' . DeclaredValues::DERIVED);
            $tree['candidateDeclarations'][DeclaredValues::DERIVED] = $measured;
        } finally {
            SyntheticTree::remove($root);
        }
        $semanticOnly = RecordedComparison::report($tree);
        self::assertSame([], $semanticOnly->failureClasses(), $semanticOnly->render());
        unset($tree['candidateDeclarations'][DeclaredValues::DERIVED]);
        self::assertArrayNotHasKey(DeclaredValues::DERIVED, $tree['candidateDeclarations']);
        $tree['candidateDeclarations'][\QmxFindingGate\DeclaredExactSurfaces::INDEX] = Tsv::render(\QmxFindingGate\DeclaredExactSurfaces::COLUMNS, [
            ['alpha', 'format:json', 'declared-exact-surfaces/json.diff', 'Measure any remaining JSON change.'],
        ]);
        $tree['candidateDeclarations']['declared-exact-surfaces/json.diff'] = "pending\n";
        $root = SyntheticTree::fixture($tree);
        try {
            [$report, $written] = RecordedComparison::derive($tree, $root);
            self::assertContains(DeclaredValues::DERIVED, $written, $report->render());
            self::assertNotContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $written, $report->render());
            self::assertSame($measured, Fs::read($root . '/finding-gate/' . DeclaredValues::DERIVED));
        } finally {
            SyntheticTree::remove($root);
        }
        $tree['candidateDeclarations'][DeclaredValues::DERIVED] = $measured;
        self::assertContains(FailureClass::DELTA_STALE, RecordedComparison::report($tree)->failureClasses());

    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itLicensesAnExactHiddenPhysicalValueAndRefusesAnUnlistedHiddenKeyWithoutWriting(): void
    {
        $records = self::records(3);
        $issues = self::issues($records, [30, 20, 10]);
        $tree = self::rankedTree($records, $issues, 2, 1);
        $candidate = $records;
        $candidate[2]['metricValue'] = 7;
        $tree['candidateFindings']['alpha'] = $candidate;
        self::publish($tree, 'candidateAnswers', $candidate, self::issues($candidate, [30, 20, 10]), 2, 1);
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'metricValue', '*', 'Change exactly one hidden physical magnitude.']]);
        $subject = 'case:alpha|format:json|record:' . ReportRecords::identity('json', $records[2]);
        $tree['declarations'][DeclaredValues::DERIVED] = Tsv::render(DeclaredValues::DERIVED_COLUMNS, [['field', 'metricValue', $subject, ValueCheck::value($records[2]['metricValue']), '7']]);
        $this->green($tree);
        $candidate[1]['threshold'] = 8;
        $tree['candidateFindings']['alpha'] = $candidate;
        self::publish($tree, 'candidateAnswers', $candidate, self::issues($candidate, [30, 20, 10]), 2, 1);
        $root = SyntheticTree::create($tree);
        try {
            $before = Fs::read($root . '/finding-gate/' . DeclaredValues::DERIVED);
            $report = new GateReport();
            $written = (new \QmxFindingGate\Gate(Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root), $report))->deriveDeclarations();
            self::assertSame([], $written);
            self::assertContains(FailureClass::VALUE_MISMATCH, $report->failureClasses(), $report->render());
            self::assertSame($before, Fs::read($root . '/finding-gate/' . DeclaredValues::DERIVED));
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itJudgesHiddenScoresAndNeverCreditsAnotherDuplicateOccurrence(): void
    {
        $records = self::records(2);
        $tree = self::rankedTree($records, self::issues($records, [30, 20]), 0, 1);
        $answer = self::answer($tree, 'case:alpha|format:json');
        $answer['ranked']['stdout'] = self::document([$records[0]], self::issues($records, [30, 19]), $records);
        $answer['physical']['stdout'] = self::document($records, self::issues($records, [30, 19]));
        $tree['candidateAnswers']['case:alpha|format:json'] = $answer;
        $this->red($tree, FailureClass::VALUE_MISMATCH);
        $x = $records[0];
        $y = $records[1];
        foreach ([true, false] as $mixed) {
            $reference = [$x, $x, $x, $y];
            $candidate = [$x, $x];
            $old = self::issues($reference, [30, 30, 30, 20]);
            $new = self::issues($candidate, $mixed ? [30, 29] : [29, 29]);
            $duplicates = self::rankedTree($reference, $old, 4);
            $duplicates['candidateFindings']['alpha'] = $candidate;
            self::publish($duplicates, 'candidateAnswers', $candidate, $new, 2);
            $duplicates['declarations'][DeclaredRecords::INDEX] = Tsv::render(DeclaredRecords::COLUMNS, [['withdrawn', 'alpha', 'json', 'format:json', '{"channel":"replay.alpha"}', 'Remove two declared exact finding occurrences.']]);
            $withdrawals = [['withdrawn', 'alpha', 'json', 'format:json', DeclaredRecords::canonical($x + ['ranking.impactScore' => 30, 'ranking.coupling.class-rank-share' => null])], ['withdrawn', 'alpha', 'json', 'format:json', DeclaredRecords::canonical($y + ['ranking.impactScore' => 20, 'ranking.coupling.class-rank-share' => null])]];
            sort($withdrawals);
            $duplicates['declarations'][DeclaredRecords::DERIVED] = Tsv::render(DeclaredRecords::DERIVED_COLUMNS, $withdrawals);
            $this->red($duplicates, $mixed ? FailureClass::RECORD_AMBIGUOUS : FailureClass::RECORD_UNDECLARED);
        }
        foreach ([1, 10] as $top) {
            $records = [$x, $x, $y];
            $duplicates = self::rankedTree($records, self::issues($records, [30, 30, 20]), min($top, 3));
            $answer = self::answer($duplicates, 'case:alpha|format:json');
            $bad = self::issues($records, [30, 29, 20]);
            $answer['ranked']['stdout'] = self::document($records, $bad);
            $answer['stdout'] = self::document($records, \array_slice($bad, 0, min($top, 3)));
            $duplicates['candidateAnswers']['case:alpha|format:json'] = $answer;
            $this->red($duplicates, FailureClass::RECORD_AMBIGUOUS);
        }
    }

    #[Test]
    public function itLicensesOnlyTheExactUniqueRankingValueAndItsDerivationKey(): void
    {
        $records = self::records(2);
        $old = self::issues($records, [30, 20]);
        $new = self::issues($records, [31, 20]);
        $tree = self::rankedTree($records, $old, 2);
        self::publish($tree, 'candidateAnswers', $records, $new, 2);
        $this->red($tree, FailureClass::VALUE_MISMATCH);
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Change one score.']]);
        $subject = 'case:alpha|format:json|record:' . ReportRecords::identity('json', $records[0]);
        $tree['declarations'][DeclaredValues::DERIVED] = Tsv::render(DeclaredValues::DERIVED_COLUMNS, [['field', 'ranking.impactScore', $subject, '30', '31']]);
        $this->green($tree);
        self::publish($tree, 'candidateAnswers', $records, self::issues($records, [31, 19]), 2);
        $this->red($tree, FailureClass::VALUE_MISMATCH);
    }

    #[Test]
    public function itMeasuresTieBreakAndInputOrderWithDeterministicDuplicateLabels(): void
    {
        $records = self::records(3);
        $old = self::issues($records, [10, 10, 10]);
        foreach ([array_reverse($records), [$records[1], $records[0], $records[2]]] as $reordered) {
            $tree = self::rankedTree($records, $old, 3);
            self::publish($tree, 'candidateAnswers', $records, self::issues($reordered, [10, 10, 10]), 3);
            $this->red($tree, FailureClass::RANKING_ORDER_MISMATCH);
        }
        $x = $records[0];
        $y = $records[1];
        $reference = [$x, $x, $y, $x];
        $candidate = [$x, $y, $x, $x];
        $tree = self::rankedTree($reference, self::issues($reference, [10, 10, 10, 10]), 4);
        self::publish($tree, 'candidateAnswers', $reference, self::issues($candidate, [10, 10, 10, 10]), 4);
        $this->red($tree, FailureClass::RANKING_ORDER_MISMATCH);

        foreach ([[$records[0]], $records] as $source) {
            $tree = self::rankedTree($records, $old, 3);
            $tree['declarations']['cases/alpha/baseline-src/src/Alpha.php'] = "<?php\n";
            $issues = self::issues($source, array_fill(0, \count($source), 10));
            $sourceAnswer = ['stdout' => self::document($source, $issues), 'ranked' => ['stdout' => self::document($source, $issues)]];
            $tree['answers']['case:alpha|check:baseline-source'] = $sourceAnswer;
            $tree['candidateAnswers']['case:alpha|check:baseline-source'] = $sourceAnswer;
            $entries = [];
            foreach ($source as $record) {
                $entries[$record['subject']] = [['channel' => $record['channel'], 'magnitudes' => [$record['metricValue']]]];
            }
            $baseline = ValueCheck::value(['version' => 13, 'scope' => ['src'], 'entries' => $entries]);
            $tree['answers']['case:alpha|baseline-file'] = ['stdout' => $baseline, 'file' => $baseline];
            if (\count($source) === 1) {
                $this->green($tree);
                continue;
            }
            $reordered = [$source[1], $source[0], $source[2]];
            $reorderedAnswer = self::document($source, self::issues($reordered, [10, 10, 10]));
            $tree['candidateAnswers']['case:alpha|check:baseline-source'] = ['stdout' => $reorderedAnswer, 'ranked' => ['stdout' => $reorderedAnswer]];
            $report = $this->reportFor($tree);
            self::assertSame([FailureClass::RANKING_ORDER_MISMATCH], $report->failureClasses(), $report->render());
            self::assertNotSame([], array_values(array_filter($report->raised(), static fn(array $row): bool => $row['class'] === FailureClass::RANKING_ORDER_MISMATCH && str_starts_with($row['scope'], 'case:alpha|check:baseline-source|record:'))), $report->render());
        }
    }

    #[Test]
    public function itIgnoresOnlyOrderOutsideBothPublishedSlices(): void
    {
        $records = self::records(3);
        $tree = self::rankedTree($records, self::issues($records, [10, 10, 10]), 1);
        self::publish($tree, 'candidateAnswers', $records, self::issues([$records[0], $records[2], $records[1]], [10, 10, 10]), 1);
        $this->green($tree);
    }

    #[Test]
    public function itJudgesLimitsAsIntervalsOnEachOriginalPublication(): void
    {
        $records = self::records(10);
        $issues = self::issues($records, array_fill(0, 10, 10));
        foreach ([[10, 9], [3, 10]] as [$before, $after]) {
            $tree = self::rankedTree($records, $issues, $before);
            self::publish($tree, 'candidateAnswers', $records, $issues, $after);
            $this->red($tree, FailureClass::VALUE_MISMATCH);
            $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'topIssues.limit', '*', 'Change the original display cap.']]);
            $rows = [];
            foreach (['format:json', 'check:output:file'] as $publication) {
                $rows[] = ['field', 'topIssues.limit', 'case:alpha|' . $publication, ValueCheck::value(($before < 10 ? '=' : '>=') . $before), ValueCheck::value(($after < 10 ? '=' : '>=') . $after)];
            }
            sort($rows);
            $tree['declarations'][DeclaredValues::DERIVED] = Tsv::render(DeclaredValues::DERIVED_COLUMNS, $rows);
            $this->green($tree);
        }
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itDerivesAnExactWithdrawalThatPullsTheNextRankedFindingIntoTheSlice(): void
    {
        $reference = self::records(3);
        $candidate = \array_slice($reference, 1);
        $tree = self::rankedTree($reference, self::issues($reference, [30, 20, 10]), 1);
        $tree['candidateFindings']['alpha'] = $candidate;
        self::publish($tree, 'candidateAnswers', $candidate, self::issues($candidate, [20, 10]), 1);
        $tree['declarations'][DeclaredRecords::INDEX] = Tsv::render(DeclaredRecords::COLUMNS, [['withdrawn', 'alpha', 'json', 'format:json', ValueCheck::value(['channel' => 'replay.alpha', 'subject' => $reference[0]['subject']]), 'Withdraw precisely the former first finding.']]);
        $deltaRows = [];
        foreach (['baseline-file', 'check:output:file', 'format:json'] as $surface) {
            $file = 'declared-delta/' . str_replace(':', '-', $surface) . '.diff';
            $deltaRows[] = ['case:alpha|' . $surface, $file, 'Measure the remaining aggregate and layout bytes of this exact withdrawal.'];
            $tree['declarations'][$file] = "a difference awaiting measurement\n";
        }
        $tree['declarations'][\QmxFindingGate\DeclaredDelta::INDEX] = Tsv::render(\QmxFindingGate\DeclaredDelta::COLUMNS, $deltaRows);
        $root = SyntheticTree::create($tree);
        try {
            $options = Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root);
            $derived = new GateReport();
            (new \QmxFindingGate\Gate($options, $derived))->deriveDeclarations();
            self::assertSame(GateReport::EXIT_GREEN, $derived->exitCode(), $derived->render());
            $rows = Tsv::rows($root . '/finding-gate/' . DeclaredRecords::DERIVED, DeclaredRecords::DERIVED_COLUMNS);
            self::assertCount(1, $rows);
            self::assertSame(DeclaredRecords::canonical($reference[0] + ['ranking.impactScore' => 30, 'ranking.coupling.class-rank-share' => null]), $rows[0]['record']);
            $green = new GateReport();
            (new \QmxFindingGate\Gate($options, $green))->compare();
            self::assertSame(GateReport::EXIT_GREEN, $green->exitCode(), $green->render());
            self::assertSame([], DeclaredValues::load($root . '/finding-gate')->intents());
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itExcludesDeclaredScoreMovesFromTheUnchangedOrderPopulation(): void
    {
        $records = self::records(2);
        $tree = self::rankedTree($records, self::issues($records, [30, 20]), 2);
        self::publish($tree, 'candidateAnswers', $records, self::issues([$records[1], $records[0]], [20, 15]), 2);
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Reduce the first score.']]);
        $subject = 'case:alpha|format:json|record:' . ReportRecords::identity('json', $records[0]);
        $tree['declarations'][DeclaredValues::DERIVED] = Tsv::render(DeclaredValues::DERIVED_COLUMNS, [['field', 'ranking.impactScore', $subject, '30', '15']]);
        $this->green($tree);
    }

    #[Test]
    public function itChecksSummaryRoundingAdviceProjectLocationTagAndDebt(): void
    {
        $records = self::records(2);
        $records[0]['recommendation'] = "Use a boundary.\nRetain this evidence.";
        $records[1] = array_replace($records[1], ['file' => null, 'line' => null, 'subject' => 'project:', 'symbol' => '', 'namespace' => null, 'namespaces' => []]);
        $issues = self::issues($records, [20, 11.25]);
        $tree = self::rankedTree($records, $issues, 2);
        $tree['cases']['alpha'][] = 'replay.alpha@project';
        $tree['static']['replay.alpha'][] = 'project';
        $tree['fixture']['replay.alpha'][] = 'project';
        $definition = ReportRecords::decode($tree['declarations']['cases/alpha/case.json']);
        $definition['channels'] = $tree['cases']['alpha'];
        $tree['declarations']['cases/alpha/case.json'] = ValueCheck::value($definition);
        self::completeReadableAnswers($tree, $records);
        $this->green($tree);
        foreach (['location', 'message', 'tag', 'debt'] as $mutation) {
            $bad = $tree;
            $text = ($tree['answers']['case:alpha|format:summary']['stdout'] ?? throw new GateError('The fixture summary is missing.'));
            $text = match ($mutation) {
                'location' => str_replace('[project]', 'src/Neighbour.php:99', $text),
                'message' => str_replace('Use a boundary.', 'Unexpected advice.', $text),
                'tag' => str_replace('[ERR]', '[WRN]', $text),
                default => str_replace('[15min]', '[16min]', $text),
            };
            $bad['candidateAnswers']['case:alpha|format:summary'] = ['stdout' => $text];
            $this->red($bad, FailureClass::SURFACE_MISMATCH);
        }
    }

    #[Test]
    public function itMeasuresRankingSchemaExtensionsAndRemovedMembersWithoutAddingAG1View(): void
    {
        $empty = self::rankedTree([], [], 0);
        $sameSchemaRoot = SyntheticTree::fixture($empty);
        $addField = static function (string $root): void {
            $path = $root . '/src/Reporting/Formatter/Json/JsonFormatter.php';
            $source = Fs::read($path);
            $changed = str_replace("                'rank' => null,", "                'rank' => null,\n                'probe' => null,", $source);
            self::assertNotSame($source, $changed);
            Fs::write($path, $changed);
        };
        try {
            $addField($sameSchemaRoot);
            $equal = RecordedComparison::reportAt($empty, $sameSchemaRoot, $addField);
            self::assertSame(GateReport::EXIT_GREEN, $equal->exitCode(), $equal->render());
            $unlicensed = RecordedComparison::reportAt($empty, $sameSchemaRoot);
            self::assertContains(FailureClass::RANKING_PROJECTION_MISMATCH, $unlicensed->failureClasses(), $unlicensed->render());
            self::assertFalse($unlicensed->sourceValid('candidate', 'case:alpha|format:json', 'repeatable'));
            self::assertTrue($unlicensed->sourceRejected('candidate', 'case:alpha|format:json', 'ranking'));
            $path = $sameSchemaRoot . '/src/Reporting/Formatter/Json/JsonFormatter.php';
            Fs::write($path, str_replace("                'probe' => null,\n", '', Fs::read($path)));
            $restored = RecordedComparison::reportAt($empty, $sameSchemaRoot);
            self::assertSame(GateReport::EXIT_GREEN, $restored->exitCode(), $restored->render());
        } finally {
            SyntheticTree::remove($sameSchemaRoot);
        }
        $mixed = SyntheticTree::clean();
        $candidateRoot = SyntheticTree::fixture($mixed);
        $referenceRoot = SyntheticTree::fixture($mixed, candidate: false);
        try {
            $path = $candidateRoot . '/src/Reporting/Formatter/Json/JsonFormatter.php';
            Fs::write($path, str_replace("            ];", "                'annotation' => null,\n            ];", Fs::read($path)));
            $answers = ReportRecords::decode(Fs::read($candidateRoot . '/replay/answers.json'));
            foreach ($answers as &$answer) {
                foreach (['stdout', 'file'] as $channel) {
                    $document = isset($answer[$channel]) ? json_decode($answer[$channel], true) : null;
                    if (!\is_array($document) || !isset($document['topIssues'])) {
                        continue;
                    }
                    foreach ($document['topIssues'] as &$issue) {
                        $issue['annotation'] = null;
                    }
                    unset($issue);
                    $answer[$channel] = ValueCheck::value($document);
                }
                foreach (['ranked', 'physical'] as $slot) {
                    if (!isset($answer[$slot]['stdout'])) {
                        continue;
                    }
                    $document = ReportRecords::decode($answer[$slot]['stdout']);
                    foreach ($document['topIssues'] as &$issue) {
                        $issue['annotation'] = null;
                    }
                    unset($issue);
                    $answer[$slot]['stdout'] = ValueCheck::value($document);
                }
            }
            unset($answer);
            Fs::write($candidateRoot . '/replay/answers.json', ValueCheck::value($answers));
            $vocabulary = \QmxFindingGate\MetricVocabulary::ofTree($candidateRoot);
            $maps = \QmxFindingGate\RenameMaps::load($candidateRoot . '/finding-gate/maps', $vocabulary);
            $run = new \QmxFindingGate\RunContext(
                Options::parse(['gate', '--candidate=' . $candidateRoot, '--reference=HEAD'], $candidateRoot),
                new GateReport(),
                \QmxFindingGate\Corpus::load($candidateRoot),
                $maps,
                \QmxFindingGate\ChannelSplit::of($maps),
                $vocabulary,
                \QmxFindingGate\Normalization::fromRules([]),
                \QmxFindingGate\Declarations::load($candidateRoot),
                $candidateRoot,
            );
            $run->supplyPublicationTree('candidate', $candidateRoot);
            $run->supplyPublicationTree('reference', $referenceRoot);
            $capture = new ReflectionMethod(RecordedComparison::class, 'capture');
            $candidate = $capture->invoke(null, $candidateRoot, $run);
            $reference = $capture->invoke(null, $referenceRoot, $run);
            $key = 'case:alpha|format:json';
            $run->rankings->supply('candidate', $candidate->rankings);
            $run->publicationForms->supply('candidate', $candidate->artifacts);
            $published = ReportRecords::extract('json', $candidate->artifacts[$key], \QmxFindingGate\EquivalenceTuple::load($candidateRoot)->fields);
            $ranking = \QmxFindingGate\RankingCheck::create($run);
            $ranking->observe('candidate', $run->corpus->cases[0], 'format:json', $published, $candidate->artifacts, compare: false);
            self::assertFalse($run->publicationForms->recordsPair($key));
            $run->publicationForms->supply('reference', [$key => '{"error":"Whole peer","exit_code":1}']);
            $ranking->observe('candidate', $run->corpus->cases[0], 'format:json', $published, $candidate->artifacts, compare: false);
            self::assertFalse($run->publicationForms->recordsPair($key));
            self::assertSame([], $run->report->failureClasses(), $run->report->render());
            $run->publicationForms->supply('reference', $reference->artifacts);
            self::assertTrue($run->publicationForms->recordsPair($key));
            try {
                $ranking->observe('candidate', $run->corpus->cases[0], 'format:json', $published, $candidate->artifacts, compare: false);
                self::fail('A complete records pair accepted an undeclared publisher field.');
            } catch (GateError $error) {
                self::assertStringContainsString('undeclared field change', $error->getMessage());
            }
            self::assertContains(FailureClass::RANKING_PROJECTION_MISMATCH, $run->report->failureClasses(), $run->report->render());
        } finally {
            SyntheticTree::remove($candidateRoot);
            SyntheticTree::remove($referenceRoot);
        }
        foreach (['added-probe', 'removed-rank', 'removed-impactScore', 'removed-file', 'removed-probe'] as $change) {
            $records = self::records(2);
            $issues = self::issues($records, [30, 20]);
            if ($change === 'removed-probe') {
                foreach ($issues as &$probed) {
                    $probed['probe'] = 7;
                }
                unset($probed);
            }
            $tree = self::rankedTree($records, $issues, 0);
            [$direction, $field] = explode('-', $change, 2);
            $tree['declarations'][DeclaredFields::INDEX] = Tsv::render(DeclaredFields::COLUMNS, [[$direction, 'json', 'ranking', $field, 'Change the explicitly classified ranked member.']]);
            $candidate = $issues;
            foreach ($candidate as &$changed) {
                if ($direction === 'added') {
                    $changed[$field] = 7;
                } else {
                    unset($changed[$field]);
                }
            }
            unset($changed);
            self::publish($tree, 'candidateAnswers', $records, $candidate, 0);
            $rows = [];
            if ($direction === 'added') {
                foreach ($issues as $issue) {
                    $rows[] = ['json', 'ranking', $field, 'alpha', 'source:format:json|join:' . RankingSchema::joinKey($issue, true), '7'];
                }
            }
            sort($rows);
            $tree['declarations'][DeclaredFields::DERIVED] = Tsv::render(DeclaredFields::DERIVED_COLUMNS, $rows);
            $prepare = static function (string $root) use ($direction, $field): void {
                $path = $root . '/src/Reporting/Formatter/Json/JsonFormatter.php';
                $source = Fs::read($path);
                $source = $direction === 'added'
                    ? str_replace("                'rank' => null,", "                'rank' => null,\n                'probe' => null,", $source)
                    : ($field === 'probe' ? str_replace("                'rank' => null,", "                'rank' => null,\n                'probe' => null,", $source) : str_replace("                '" . $field . "' => null,\n", '', $source));
                Fs::write($path, $source);
            };
            if ($change === 'removed-probe') {
                $root = SyntheticTree::fixture($tree);
                try {
                    $report = RecordedComparison::reportAt($tree, $root, $prepare);
                } finally {
                    SyntheticTree::remove($root);
                }
            } else {
                $report = $this->reportFor($tree, $prepare);
            }
            self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $change . ': ' . $report->render());
            self::assertNotContains('ranking', \QmxFindingGate\ReportViews::views('json'));
        }
        $records = self::records(1);
        $issues = self::issues($records, [30]);
        $tree = self::rankedTree($records, $issues, 0);
        self::completeReadableAnswers($tree, $records);
        $candidateRecords = $records;
        $candidateRecords[0]['message'] = 'Licensed replacement message';
        $candidateIssues = self::issues($candidateRecords, [30]);
        $candidateIssues[0]['probe'] = 7;
        $tree['candidateFindings']['alpha'] = $candidateRecords;
        self::publish($tree, 'candidateAnswers', $candidateRecords, $candidateIssues, 0);
        $candidateReadable = $tree;
        self::completeReadableAnswers($candidateReadable, $candidateRecords);
        foreach (['format:gitlab', 'format:checkstyle', 'format:text', 'format:text-detail', 'show-suppressed', 'format:github'] as $surface) {
            $tree['candidateAnswers']['case:alpha|' . $surface] = $candidateReadable['answers']['case:alpha|' . $surface];
        }
        $tree['candidateDeclarations'][DeclaredFields::INDEX] = Tsv::render(DeclaredFields::COLUMNS, [
            ['added', 'json', 'ranking', 'probe', 'The ranked publisher adds a measured member.'],
        ]);
        $tree['candidateDeclarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [
            ['field', 'message', '*', 'The finding message changes.'],
        ]);
        $root = SyntheticTree::fixture($tree);
        try {
            $path = $root . '/src/Reporting/Formatter/Json/JsonFormatter.php';
            Fs::write($path, str_replace("                'rank' => null,", "                'rank' => null,\n                'probe' => null,", Fs::read($path)));
            [$semantic, $semanticWritten] = RecordedComparison::derive($tree, $root);
            self::assertSame([FailureClass::SURFACE_MISMATCH], $semantic->failureClasses(), $semantic->render());
            self::assertContains(DeclaredFields::DERIVED, $semanticWritten, $semantic->render());
            self::assertContains(DeclaredValues::DERIVED, $semanticWritten, $semantic->render());
            self::assertSame([FailureClass::SURFACE_MISMATCH], RecordedComparison::reportAt($tree, $root)->failureClasses());
            Fs::write($root . '/finding-gate/' . \QmxFindingGate\DeclaredExactSurfaces::INDEX, Tsv::render(\QmxFindingGate\DeclaredExactSurfaces::COLUMNS, [
                ['alpha', 'format:json', 'declared-exact-surfaces/schema-value.diff', 'Measure any remaining complete finding authority.'],
            ]));
            Fs::write($root . '/finding-gate/declared-exact-surfaces/schema-value.diff', "pending\n");
            [$redundant, $redundantWritten] = RecordedComparison::derive($tree, $root);
            self::assertNotContains(\QmxFindingGate\DeclaredExactSurfaces::INDEX, $redundantWritten, $redundant->render());
            self::assertSame("pending\n", Fs::read($root . '/finding-gate/declared-exact-surfaces/schema-value.diff'));
            self::assertContains(FailureClass::DELTA_STALE, RecordedComparison::reportAt($tree, $root)->failureClasses());
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    public function itSuppliesRankingFieldsOnceAsTheFullOwnSourceUnionWithDuplicateOccurrences(): void
    {
        $main = self::records(1);
        $source = [$main[0], $main[0]];
        $mainIssues = self::issues($main, [30]);
        $sourceIssues = self::issues($source, [30, 30]);
        $tree = self::rankedTree($main, $mainIssues, 0);
        $tree['declarations']['cases/alpha/baseline-src/src/Alpha.php'] = "<?php\n";
        $tree['answers']['case:alpha|check:baseline-source'] = ['stdout' => self::document($source, []), 'ranked' => ['stdout' => self::document($source, $sourceIssues)]];
        $baseline = ValueCheck::value(['version' => 13, 'scope' => ['src'], 'entries' => [$main[0]['subject'] => [['channel' => $main[0]['channel'], 'magnitudes' => [$main[0]['metricValue'], $main[0]['metricValue']]]]]]);
        $tree['answers']['case:alpha|baseline-file'] = ['stdout' => $baseline, 'file' => $baseline];
        $tree['declarations'][DeclaredFields::INDEX] = Tsv::render(DeclaredFields::COLUMNS, [['added', 'json', 'ranking', 'probe', 'Measure every complete own ranked source.']]);
        $rows = [];
        foreach (['format:json' => $mainIssues, 'check:baseline-source' => $sourceIssues] as $view => $issues) {
            $probe = $view === 'format:json' ? 7 : 8;
            foreach ($issues as &$issue) {
                $rows[] = ['json', 'ranking', 'probe', 'alpha', 'source:' . $view . '|join:' . RankingSchema::joinKey($issue, true), (string) $probe];
                $issue['probe'] = $probe;
            }
            unset($issue);
            $physical = $view === 'format:json' ? $main : $source;
            $tree['candidateAnswers']['case:alpha|' . $view] = ['stdout' => self::document($physical, []), 'ranked' => ['stdout' => self::document($physical, $issues)]];
        }
        sort($rows);
        $tree['declarations'][DeclaredFields::DERIVED] = Tsv::render(DeclaredFields::DERIVED_COLUMNS, $rows);
        $prepare = static function (string $root): void {
            $path = $root . '/src/Reporting/Formatter/Json/JsonFormatter.php';
            Fs::write($path, str_replace("                'rank' => null,", "                'rank' => null,\n                'probe' => null,", Fs::read($path)));
        };
        $report = $this->reportFor($tree, $prepare);
        self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());
        self::assertCount(3, $rows);
        $swapped = $tree;
        $swapped['declarations'][DeclaredFields::DERIVED] = Tsv::render(DeclaredFields::DERIVED_COLUMNS, array_map(static fn(array $row): array => array_replace($row, [4 => str_replace('source:check:baseline-source', 'source:format:json', $row[4])]), $rows));
        $report = $this->reportFor($swapped, $prepare);
        self::assertContains(FailureClass::FIELD_VALUES_MISMATCH, $report->failureClasses(), $report->render());

        $mixedRoot = SyntheticTree::fixture($tree);
        $mixedReference = SyntheticTree::fixture($tree, candidate: false);
        try {
            $prepare($mixedRoot);
            $vocabulary = \QmxFindingGate\MetricVocabulary::ofTree($mixedRoot);
            $maps = \QmxFindingGate\RenameMaps::load($mixedRoot . '/finding-gate/maps', $vocabulary);
            $run = new \QmxFindingGate\RunContext(
                Options::parse(['gate', '--candidate=' . $mixedRoot, '--reference=HEAD'], $mixedRoot),
                new GateReport(),
                \QmxFindingGate\Corpus::load($mixedRoot),
                $maps,
                \QmxFindingGate\ChannelSplit::of($maps),
                $vocabulary,
                \QmxFindingGate\Normalization::fromRules([]),
                \QmxFindingGate\Declarations::load($mixedRoot),
                $mixedRoot,
            );
            $run->supplyPublicationTree('candidate', $mixedRoot);
            $run->supplyPublicationTree('reference', $mixedReference);
            $capture = new ReflectionMethod(RecordedComparison::class, 'capture');
            $candidate = $capture->invoke(null, $mixedRoot, $run);
            $reference = $capture->invoke(null, $mixedReference, $run);
            $run->rankings->supply('candidate', $candidate->rankings);
            $run->rankings->supply('reference', $reference->rankings);
            $run->publicationForms->supply('candidate', $candidate->artifacts);
            $run->publicationForms->supply('reference', array_replace($reference->artifacts, ['case:alpha|format:json' => '{"error":"Whole peer","exit_code":1}', 'case:alpha|check:baseline' => '{"error":"Whole peer","exit_code":1}']));
            self::assertFalse($run->publicationForms->recordsPair('case:alpha|format:json'));
            self::assertTrue($run->publicationForms->recordsPair('case:alpha|check:baseline-source'));
            $ranking = \QmxFindingGate\RankingCheck::create($run);
            foreach (['candidate' => $candidate, 'reference' => $reference] as $side => $sourceCapture) {
                foreach ($side === 'candidate' ? ['format:json', 'check:baseline-source'] : ['check:baseline-source'] as $view) {
                    $key = 'case:alpha|' . $view;
                    $published = ReportRecords::extract('json', $sourceCapture->artifacts[$key], \QmxFindingGate\EquivalenceTuple::load($mixedRoot)->fields);
                    $ranking->observe($side, $run->corpus->cases[0], $view, $published, $sourceCapture->artifacts);
                }
            }
            $run->declarations->fields->registerRequired($run->corpus, $run->capturePlan);
            $ranking->supplyFields('alpha');
            foreach ($run->declarations->fields->measurements('json', $run->publicationForms) as $measurement) {
                if ($measurement['view'] !== 'ranking') {
                    continue;
                }
                self::assertCount(2, $measurement['records']);
                foreach ($measurement['records'] as $row) {
                    self::assertStringStartsWith('source:check:baseline-source|join:', $row['record']);
                }
            }

            $late = new \QmxFindingGate\RunContext(
                Options::parse(['gate', '--candidate=' . $mixedRoot, '--reference=HEAD'], $mixedRoot),
                new GateReport(),
                \QmxFindingGate\Corpus::load($mixedRoot),
                $maps,
                \QmxFindingGate\ChannelSplit::of($maps),
                $vocabulary,
                \QmxFindingGate\Normalization::fromRules([]),
                \QmxFindingGate\Declarations::load($mixedRoot),
                $mixedRoot,
            );
            $late->supplyPublicationTree('candidate', $mixedRoot);
            $late->supplyPublicationTree('reference', $mixedReference);
            $late->rankings->supply('candidate', $candidate->rankings);
            $late->rankings->supply('reference', $reference->rankings);
            $late->publicationForms->supply('candidate', $candidate->artifacts);
            $late->publicationForms->supply('reference', [
                'case:alpha|check:baseline-source' => $reference->artifacts['case:alpha|check:baseline-source'],
                'case:alpha|check:baseline' => '{"error":"Whole peer","exit_code":1}',
            ]);
            $lateRanking = \QmxFindingGate\RankingCheck::create($late);
            foreach (['format:json', 'check:baseline-source'] as $view) {
                $key = 'case:alpha|' . $view;
                $published = ReportRecords::extract('json', $candidate->artifacts[$key], \QmxFindingGate\EquivalenceTuple::load($mixedRoot)->fields);
                $lateRanking->observe('candidate', $late->corpus->cases[0], $view, $published, $candidate->artifacts);
            }
            $baselineKey = 'case:alpha|check:baseline-source';
            $referencePublished = ReportRecords::extract('json', $reference->artifacts[$baselineKey], \QmxFindingGate\EquivalenceTuple::load($mixedRoot)->fields);
            $lateRanking->observe('reference', $late->corpus->cases[0], 'check:baseline-source', $referencePublished, $reference->artifacts);
            $late->declarations->fields->registerRequired($late->corpus, $late->capturePlan);
            $lateRanking->supplyFields('alpha');
            foreach ($late->declarations->fields->requiredPublications('alpha') as $required) {
                if ($required['view'] === 'ranking') {
                    self::assertFalse($required['supplied']);
                }
            }
            $late->publicationForms->supply('reference', ['case:alpha|format:json' => $reference->artifacts['case:alpha|format:json']]);
            $referencePublished = ReportRecords::extract('json', $reference->artifacts['case:alpha|format:json'], \QmxFindingGate\EquivalenceTuple::load($mixedRoot)->fields);
            $lateRanking->observe('reference', $late->corpus->cases[0], 'format:json', $referencePublished, $reference->artifacts);
            $lateRanking->supplyFields('alpha');
            foreach ($late->declarations->fields->measurements('json', $late->publicationForms) as $measurement) {
                if ($measurement['view'] !== 'ranking') {
                    continue;
                }
                self::assertCount(3, $measurement['records']);
                self::assertContains('source:format:json|join:', array_map(static fn(array $row): string => substr($row['record'], 0, 24), $measurement['records']));
            }
        } finally {
            SyntheticTree::remove($mixedRoot);
            SyntheticTree::remove($mixedReference);
        }
        $unlicensed = $tree;
        unset($unlicensed['declarations'][DeclaredFields::INDEX], $unlicensed['declarations'][DeclaredFields::DERIVED]);
        $root = SyntheticTree::fixture($unlicensed);
        $referenceRoot = SyntheticTree::fixture($unlicensed, candidate: false);
        try {
            $prepare($root);
            $vocabulary = \QmxFindingGate\MetricVocabulary::ofTree($root);
            $maps = \QmxFindingGate\RenameMaps::load($root . '/finding-gate/maps', $vocabulary);
            $run = new \QmxFindingGate\RunContext(
                Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root),
                new GateReport(),
                \QmxFindingGate\Corpus::load($root),
                $maps,
                \QmxFindingGate\ChannelSplit::of($maps),
                $vocabulary,
                \QmxFindingGate\Normalization::fromRules([]),
                \QmxFindingGate\Declarations::load($root),
                $root,
            );
            $run->supplyPublicationTree('candidate', $root);
            $run->supplyPublicationTree('reference', $referenceRoot);
            $json = '{"violations":[],"topIssues":[]}';
            $wholeKey = 'case:alpha|format:json';
            $recordsKey = 'case:alpha|check:baseline-source';
            $run->publicationForms->supply('candidate', [$wholeKey => $json, $recordsKey => $json]);
            $fields = new ReflectionMethod(\QmxFindingGate\RankingCheck::class, 'fields');
            $ranking = \QmxFindingGate\RankingCheck::create($run);
            self::assertContains('probe', $fields->invoke($ranking, 'candidate', $wholeKey));
            self::assertFalse($run->publicationForms->recordsPair($wholeKey));
            $run->publicationForms->supply('reference', [$wholeKey => '{"error":"Whole peer","exit_code":1}', $recordsKey => $json]);
            self::assertContains('probe', $fields->invoke($ranking, 'candidate', $wholeKey));
            self::assertFalse($run->publicationForms->recordsPair($wholeKey));
            self::assertTrue($run->publicationForms->recordsPair($recordsKey));
            try {
                $fields->invoke($ranking, 'candidate', $recordsKey);
                self::fail('The eligible second key reused a deferred field comparison.');
            } catch (GateError $error) {
                self::assertStringContainsString('undeclared field change', $error->getMessage());
            }
        } finally {
            SyntheticTree::remove($root);
            SyntheticTree::remove($referenceRoot);
        }
    }

    #[Test]
    public function itUsesOwnBaselineRankingForPromotedBreachAndRejectsItsScoreAndPrefixDrift(): void
    {
        $records = self::records(2);
        $issues = self::issues($records, [30, 20]);
        $tree = self::rankedTree($records, $issues, 2);
        $tree['declarations']['cases/alpha/baseline-src/src/Alpha.php'] = "<?php\n";
        $breach = array_replace($records[0], ['severity' => 'error', 'metricValue' => 4, 'baselineVerdict' => 'worsened', 'acceptedLevel' => ['shape' => 'magnitude', 'describe' => '3', 'count' => 1]]);
        $promoted = self::issues([$breach], [60]);
        $baseline = ['stdout' => self::document([$breach], $promoted), 'ranked' => ['stdout' => self::document([$breach], $promoted)]];
        $tree['answers']['case:alpha|check:baseline'] = $baseline;
        $this->green($tree);
        $bad = $tree;
        $changed = self::issues([$breach], [59]);
        $bad['candidateAnswers']['case:alpha|check:baseline'] = ['stdout' => self::document([$breach], $changed), 'ranked' => ['stdout' => self::document([$breach], $changed)]];
        $this->red($bad, FailureClass::VALUE_MISMATCH);
        $bad = $tree;
        $bad['candidateAnswers']['case:alpha|check:baseline'] = ['stdout' => self::document($records, [array_replace($issues[1], ['rank' => 1])]), 'ranked' => ['stdout' => self::document($records, $issues)]];
        $this->red($bad, FailureClass::RANKING_PROJECTION_MISMATCH);
    }

    #[Test]
    public function itKeepsTheReferencePairLabelWhenADeclaredMessageChanges(): void
    {
        $records = self::records(2);
        $tree = self::rankedTree($records, self::issues($records, [30, 20]), 2);
        $changed = $records;
        $changed[0]['message'] = 'New advice with the same identity.';
        $tree['candidateFindings']['alpha'] = $changed;
        self::publish($tree, 'candidateAnswers', $changed, self::issues($changed, [30, 20]), 2);
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'message', '*', 'Change a matched message.']]);
        $subject = 'case:alpha|format:json|record:' . ReportRecords::identity('json', $records[0]);
        $tree['declarations'][DeclaredValues::DERIVED] = Tsv::render(DeclaredValues::DERIVED_COLUMNS, [['field', 'message', $subject, ValueCheck::value($records[0]['message']), ValueCheck::value($changed[0]['message'])]]);
        $this->green($tree);
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itDerivesOnlyDeclaredScoreKeysAndUsesTheSameLcsForExactOrderRows(): void
    {
        $records = self::records(3);
        $tree = self::rankedTree($records, self::issues($records, [10, 10, 10]), 3);
        self::publish($tree, 'candidateAnswers', $records, self::issues(array_reverse($records), [10, 10, 10]), 3);
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['order', 'ranking', '*', 'Reverse equal-score occurrences.']]);
        $root = SyntheticTree::create($tree);
        try {
            $options = Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root);
            $report = new GateReport();
            $paths = (new \QmxFindingGate\Gate($options, $report))->deriveDeclarations();
            self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());
            self::assertContains(DeclaredValues::DERIVED, $paths);
            $rows = Tsv::rows($root . '/finding-gate/' . DeclaredValues::DERIVED, DeclaredValues::DERIVED_COLUMNS);
            self::assertCount(2, $rows);
            self::assertSame(['order', 'order'], array_column($rows, 'kind'));
            self::assertSame(['ranking', 'ranking'], array_column($rows, 'key'));
            self::assertContains(['2', '2'], array_map(static fn(array $row): array => [$row['from'], $row['to']], $rows));
            $green = new GateReport();
            (new \QmxFindingGate\Gate($options, $green))->compare();
            self::assertSame(GateReport::EXIT_GREEN, $green->exitCode(), $green->render());
            $bytes = Fs::read($root . '/finding-gate/' . DeclaredValues::DERIVED);
            Fs::write($root . '/finding-gate/' . DeclaredValues::DERIVED, str_replace("\t2\t2\n", "\t2\t3\n", $bytes));
            $red = new GateReport();
            (new \QmxFindingGate\Gate($options, $red))->compare();
            self::assertContains(FailureClass::VALUE_MISMATCH, $red->failureClasses(), $red->render());
        } finally {
            SyntheticTree::remove($root);
        }
        $tree = self::rankedTree($records, self::issues($records, [30, 20, 10]), 3);
        self::publish($tree, 'candidateAnswers', $records, self::issues([$records[1], $records[0], $records[2]], [20, 15, 10]), 3);
        $tree['declarations'][DeclaredValues::INDEX] = Tsv::render(DeclaredValues::COLUMNS, [['field', 'ranking.impactScore', '*', 'Only a score is declared.']]);
        $root = SyntheticTree::create($tree);
        try {
            $report = new GateReport();
            (new \QmxFindingGate\Gate(Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root), $report))->deriveDeclarations();
            self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());
            $rows = Tsv::rows($root . '/finding-gate/' . DeclaredValues::DERIVED, DeclaredValues::DERIVED_COLUMNS);
            self::assertSame(['field'], array_column($rows, 'kind'));
            self::assertSame(['ranking.impactScore'], array_column($rows, 'key'));
        } finally {
            SyntheticTree::remove($root);
        }
    }

    #[Test]
    #[Group('finding-gate-e2e')]
    public function itRaisesThePlantedRankingFailuresThroughThePublicGate(): void
    {
        foreach (RankingPlants::scenarios() as $witness) {
            $tree = $witness['plant'](SyntheticTree::clean());
            if ($witness['id'] === 'ranking-unchanged-order') {
                self::assertSame($tree['answers']['case:ranking-order|format:summary'], $tree['candidateAnswers']['case:ranking-order|format:summary']);
            }
            $report = $this->reportFor($tree, public: true);
            if ($witness['id'] === 'ranking-unchanged-order') {
                self::assertNotContains(FailureClass::SURFACE_MISMATCH, $report->failureClasses(), $report->render());
            }
            $observed = array_map(static fn(array $raised): array => [$raised['class'], $raised['scope']], $report->raised());
            foreach ($witness['expect'] as $pattern) {
                [$failure, $scope] = $pattern;
                self::assertNotSame([], array_values(array_filter($observed, static fn(array $row): bool => $row[0] === $failure && fnmatch($scope, $row[1]))), $witness['id'] . ': ' . ValueCheck::value($observed));
            }
            foreach ($observed as $row) {
                $allowed = array_filter($witness['expect'], static fn(array $pattern): bool => $row[0] === $pattern[0] && fnmatch($pattern[1], $row[1]));
                $allowed = [...$allowed, ...array_filter($witness['tolerate'], static fn(array $pattern): bool => $row[0] === $pattern[0] && fnmatch($pattern[1], $row[1]))];
                self::assertNotSame([], $allowed, $witness['id'] . ': ' . ValueCheck::value($row));
            }
            foreach ($witness['tolerate'] as $pattern) {
                self::assertNotSame([], array_filter($observed, static fn(array $row): bool => $row[0] === $pattern[0] && fnmatch($pattern[1], $row[1])), $witness['id'] . ': idle toleration');
            }
        }
    }

    #[Test]
    public function itRaisesNondeterminismWhenTwoCandidatePassesDecideBaselineEligibilityDifferently(): void
    {
        $tree = SyntheticTree::clean();
        $repeat = static fn(\QmxFindingGate\CaptureResult $capture): \QmxFindingGate\CaptureResult => $capture;
        $flip = static fn(\QmxFindingGate\CaptureResult $capture): \QmxFindingGate\CaptureResult => new \QmxFindingGate\CaptureResult(
            $capture->artifacts,
            $capture->rankings,
            array_map(static fn(array $groups): array => array_map(static fn(bool $eligible): bool => !$eligible, $groups), $capture->baselineEligibility),
        );
        foreach (['repeated' => $repeat, 'flipped' => $flip] as $pass => $second) {
            $root = SyntheticTree::fixture($tree);
            try {
                [$report] = RecordedComparison::derive($tree, $root, null, $second);
            } finally {
                SyntheticTree::remove($root);
            }
            $scopes = array_column(array_filter($report->raised(), static fn(array $failure): bool => $failure['class'] === FailureClass::NONDETERMINISM_UNDECLARED), 'scope');
            if ($pass === 'repeated') {
                self::assertSame([], $report->raised(), $report->render());
            } else {
                self::assertContains('baseline eligibility', $scopes, $report->render());
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private static function records(int $count): array
    {
        $base = SyntheticTree::clean()['findings']['alpha'][0];
        $records = [];
        for ($index = 0; $index < $count; ++$index) {
            $records[] = array_replace($base, ['file' => 'src/Item' . $index . '.php', 'subject' => 'declaration:callable:Replay\\Item' . $index . '::run@src/Item' . $index . '.php', 'symbol' => 'Replay\\Item' . $index . '::run', 'message' => 'Issue ' . $index]);
        }
        return $records;
    }

    /** @param list<array<string,mixed>> $records
     * @param list<int|float> $scores
     *
     * @return list<array<string,mixed>>
     */
    private static function issues(array $records, array $scores): array
    {
        return array_map(static fn(array $record, int $index): array => self::issue($record, $index + 1, $scores[$index]), $records, array_keys($records));
    }

    /** @param list<array<string,mixed>> $records
     * @param list<array<string,mixed>> $issues
     *
     * @return Specification
     */
    private static function rankedTree(array $records, array $issues, int $slice, ?int $shown = null): array
    {
        $tree = SyntheticTree::clean();
        $tree['findings']['alpha'] = $records;
        $tree['declarations']['cases/alpha/case.json'] = self::definition();
        self::publish($tree, 'answers', $records, $issues, $slice, $shown);
        foreach (['format:html', 'format:checkstyle', 'format:sarif', 'format:gitlab', 'format:text', 'format:text-detail', 'format:github', 'show-suppressed'] as $surface) {
            $tree['answers']['case:alpha|' . $surface] = ['stdout' => 'Unchanged whole publication for ' . $surface . "\n"];
            $tree['candidateAnswers']['case:alpha|' . $surface] = $tree['answers']['case:alpha|' . $surface];
        }
        $tree['candidateAnswers']['case:alpha|format:summary'] = $tree['answers']['case:alpha|format:summary'];
        return $tree;
    }

    /** @param Specification $tree
     * @param list<array<string,mixed>> $records
     * @param list<array<string,mixed>> $issues
     * @param 'answers'|'candidateAnswers' $side
     */
    private static function publish(array &$tree, string $side, array $records, array $issues, int $slice, ?int $shown = null): void
    {
        $shown ??= \count($records);
        $published = \array_slice($records, 0, $shown);
        $answer = ['stdout' => self::document($published, \array_slice($issues, 0, $slice), $records), 'ranked' => ['stdout' => self::document($published, $issues, $records)]];
        if ($shown < \count($records)) {
            $answer['physical'] = ['stdout' => self::document($records, $issues)];
        }
        $tree[$side]['case:alpha|format:json'] = $answer;
        foreach (['check:output', 'check:parallel'] as $alias) {
            $tree[$side]['case:alpha|' . $alias] = $alias === 'check:output' ? ['file' => $answer['stdout']] : ['stdout' => $answer['stdout']];
        }
        $text = "Analysis complete\n";
        foreach (\array_slice($issues, 0, $slice) as $issue) {
            $record = null;
            foreach ($records as $physical) {
                if (RankingSchema::joinKey($physical, false) === RankingSchema::joinKey($issue, true)) {
                    $record = $physical;
                    break;
                }
            }
            if ($record === null) {
                throw new GateError('The test summary has no matching physical record.');
            }
            $tag = match ($issue['severity']) {
                'error' => 'ERR', 'warning' => 'WRN', default => 'INF',
            };
            $location = $issue['file'] === null ? '[project]' : $issue['file'] . ($issue['line'] === null ? '' : ':' . $issue['line']);
            $symbol = $issue['symbol'] === '' ? '' : ' (' . substr($issue['symbol'], (int) strrpos('\\' . $issue['symbol'], '\\')) . ')';
            $text .= '  ' . $issue['rank'] . '. [' . $tag . '] ' . \sprintf('%.1f', $issue['impactScore']) . '  ' . $location . "  [15min]\n         " . $record['code'] . ': ' . $record['message'] . $symbol . "\n";
            $text .= $record['recommendation'] === null ? '' : '         Recommendation: ' . $record['recommendation'] . "\n";
            $baseline = SyntheticTree::baselineText($record);
            $text .= $baseline === null ? '' : '         ' . $baseline . "\n";
        }
        if ($side === 'answers') {
            $tree[$side]['case:alpha|format:summary'] = ['stdout' => $text];
        }
    }

    /** @param list<string> $args */
    private static function definition(array $args = []): string
    {
        return ValueCheck::value(['id' => 'alpha', 'description' => 'Independent ranked publication.', 'paths' => ['src'], 'config' => 'qmx.yaml', 'args' => $args, 'channels' => ['replay.alpha@callable']]);
    }

    /** @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private static function issue(array $record, int $rank, int|float $score): array
    {
        return ['rank' => $rank, ...array_intersect_key($record, array_flip(RankingSchema::PROJECTION)), 'impactScore' => $score, 'coupling.class-rank-share' => null, 'debtMinutes' => $record['techDebtMinutes']];
    }

    /** @param list<array<string,mixed>> $records
     * @param list<array<string,mixed>> $issues
     * @param list<array<string,mixed>>|null $full
     */
    private static function document(array $records, array $issues, ?array $full = null): string
    {
        $full ??= $records;
        $counts = [];
        foreach ($full as $record) {
            $rule = (string) $record['rule'];
            $counts[$rule] = ($counts[$rule] ?? 0) + 1;
        }
        return ValueCheck::value(['topIssues' => $issues, 'violations' => $records, 'violationsMeta' => ['total' => \count($full), 'shown' => \count($records), 'limit' => \count($records) < \count($full) ? \count($records) : null, 'truncated' => \count($records) < \count($full), 'byRule' => $counts]]);
    }

    /** @param Specification $tree
     * @param list<array<string,mixed>> $records
     */
    private static function completeReadableAnswers(array &$tree, array $records): void
    {
        $answers = SyntheticTree::caseAnswers('alpha', $records, false, []);
        foreach (['format:gitlab', 'format:checkstyle', 'format:text', 'format:text-detail', 'show-suppressed', 'format:github'] as $surface) {
            $tree['answers']['case:alpha|' . $surface] = $answers['case:alpha|' . $surface];
            $tree['candidateAnswers']['case:alpha|' . $surface] = $answers['case:alpha|' . $surface];
        }
    }

    /** @param Specification $tree
     * @return array{stdout:string,ranked:array{stdout:string,stderr?:string,exit?:int},physical?:array{stdout:string,stderr?:string,exit?:int}}
     */
    private static function answer(array $tree, string $key): array
    {
        $answer = $tree['answers'][$key];
        if (!isset($answer['stdout'], $answer['ranked']['stdout'])) {
            throw new GateError('The fixture requires an original and complete ranked stdout.');
        }
        $result = ['stdout' => $answer['stdout'], 'ranked' => ['stdout' => $answer['ranked']['stdout']]];
        if (isset($answer['physical']['stdout'])) {
            $result['physical'] = ['stdout' => $answer['physical']['stdout']];
        }
        return $result;
    }

    /** @param Specification $tree */
    private function green(array $tree): void
    {
        $report = $this->reportFor($tree);
        self::assertSame(GateReport::EXIT_GREEN, $report->exitCode(), $report->render());
    }

    /** @param Specification $tree */
    private function red(array $tree, string $failure): void
    {
        $report = $this->reportFor($tree);
        self::assertContains($failure, $report->failureClasses(), $report->render());
    }

    /** @param Specification $tree
     * @param (callable(string):void)|null $prepare
     */
    private function reportFor(array $tree, ?callable $prepare = null, bool $public = false): GateReport
    {
        if (!$public) {
            return RecordedComparison::report($tree, $prepare);
        }
        $root = SyntheticTree::create($tree);
        try {
            if ($prepare !== null) {
                $prepare($root);
            }
            $report = new GateReport();
            ob_start();
            try {
                GateModes::run(Options::parse(['gate', '--candidate=' . $root, '--reference=HEAD'], $root), $report);
            } finally {
                ob_end_clean();
            }
            return $report;
        } finally {
            SyntheticTree::remove($root);
        }
    }

    private static function plantRepeatedCaptureChange(string $root, string $change, int $pass = 2): void
    {
        $plant = <<<'PHP'
            if ($key === 'case:alpha|format:json' && in_array($capture, ['ranked', 'physical'], true)) {
                $counter = $tree . '/replay/ranking-pass-count';
                if ($capture === 'ranked') {
                    file_put_contents($counter, (string) ((is_file($counter) ? (int) file_get_contents($counter) : 0) + 1));
                }
                if ((int) file_get_contents($counter) === REPEATED_PASS) {
                    $document = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
                    $change = 'REPEATED_CHANGE';
                    if ($change === 'multiplicity') {
                        $issues = $document['topIssues'];
                        $document['topIssues'] = [$issues[0], $issues[2], $issues[2], $issues[2]];
                        foreach ($document['topIssues'] as $position => &$issue) {
                            $issue['rank'] = $position + 1;
                        }
                        unset($issue);
                        if ($capture === 'physical') {
                            $records = $document['violations'];
                            $document['violations'] = [$records[0], $records[2], $records[2], $records[2]];
                        }
                    } elseif ($change === 'threshold') {
                        $document['topIssues'][1]['threshold'] += 1;
                        if (isset($document['violations'][1])) {
                            $document['violations'][1]['threshold'] += 1;
                        }
                    } elseif ($change === 'order' && $capture === 'ranked') {
                        $document['topIssues'] = array_reverse($document['topIssues']);
                        foreach ($document['topIssues'] as $position => &$issue) {
                            $issue['rank'] = $position + 1;
                            $issue = array_reverse($issue, true);
                        }
                        unset($issue);
                    } elseif ($capture === 'ranked' && $change !== 'threshold') {
                        $document['topIssues'][0][$change] = (float) ($document['topIssues'][0][$change] ?? 0) + 1;
                    }
                    $stdout = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
                }
            }
            echo $stdout;
            PHP;
        $plant = str_replace(['REPEATED_PASS', 'REPEATED_CHANGE'], [(string) $pass, $change], $plant);
        $path = $root . '/bin/qmx';
        $binary = Fs::read($path);
        self::assertSame(1, substr_count($binary, 'echo $stdout;'));
        Fs::write($path, str_replace('echo $stdout;', $plant, $binary));
    }
}
