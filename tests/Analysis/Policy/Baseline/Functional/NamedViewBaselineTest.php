<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineEntryTightening;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(BaselineCeilingStage::class)]
#[CoversClass(BaselineEntryTightening::class)]
final class NamedViewBaselineTest extends TestCase
{
    private const string CHANNEL = 'architecture.internal-access';
    private const string DENIED = 'architecture.layer-violation';
    private const string CYCLE = 'architecture.group-cycle';
    private const string SOURCE = 'src/Client.php';
    private const string SUBJECT = 'declaration:class:App\Client@src/Client.php';
    private const string BASELINE = 'baseline.json';
    private string $cwd;
    private string $root;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->root = TempDirectory::create('qmx-view-baseline-');
        chdir($this->root);
        mkdir('src');
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents('src/Hidden.php', '<?php namespace App; class Hidden {}');
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; }');
        $this->configure();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itCountsStrictLeaksAcrossVisibilityAndLayerNameChanges(): void
    {
        $options = ['--only-rule' => ['architecture.contract-leak']];
        $config = <<<'YAML'
            architecture:
              layers:
                - {name: service, patterns: ['App\**'], exposes: ['App\Client'], encapsulation: strict}
            YAML;
        file_put_contents('qmx.yaml', $config);
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { private Hidden $first; }');
        $this->execute(BaselineGenerateCommand::class, $options);
        file_put_contents('qmx.yaml', str_replace('service', 'renamed', $config));
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; }');
        self::assertSame([], $this->findings($this->execute(CheckCommand::class, $options)));
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; private Hidden $second; }');
        $breaches = $this->findings($this->execute(CheckCommand::class, $options, 2));
        self::assertSame(['worsened', 'worsened'], array_column($breaches, 'baselineVerdict'));
    }

    #[Test]
    public function itComparesEverySiteAgainstOnlyItsOwnViewsCount(): void
    {
        $baseline = $this->capture();
        self::assertSame([self::SUBJECT], array_keys($baseline['entries']));
        $entries = $baseline['entries'][self::SUBJECT];
        self::assertSame([1, 1], array_column($entries, 'count'));
        self::assertCount(2, array_unique(array_column($entries, 'occurrence')));
        foreach ($entries as $entry) {
            self::assertSame(self::CHANNEL, $entry['channel']);
            self::assertSame(['target' => 'class:App\Hidden', 'type' => 'property_type'], $entry['edge']);
        }
        self::assertSame([], $this->findings($this->check()));

        file_put_contents(self::SOURCE, <<<'PHP'
            <?php namespace App;
            class Client {
                public Hidden $first;
                public Hidden $second;
            }
            PHP);
        $breaches = $this->findings($this->check(exit: 2));
        self::assertEqualsCanonicalizing(['roles', 'roles', 'subjects', 'subjects'], array_column($breaches, 'view'));
        $roles = array_column($breaches, 'occurrence', 'view')['roles'];
        foreach ($baseline['entries'][self::SUBJECT] as $i => $entry) {
            if ($entry['occurrence'] === $roles) {
                $baseline['entries'][self::SUBJECT][$i]['count'] = 2;
            }
        }
        file_put_contents(self::BASELINE, json_encode($baseline, \JSON_THROW_ON_ERROR));
        $remaining = $this->findings($this->check(self::SOURCE, 2));
        self::assertSame(['subjects', 'subjects'], array_column($remaining, 'view'));
        self::assertEqualsCanonicalizing([3, 4], array_column($remaining, 'line'));
        foreach ($remaining as $finding) {
            self::assertSame('worsened', $finding['baselineVerdict']);
            self::assertSame(1, $finding['acceptedLevel']['count']);
            self::assertSame('error', $finding['severity']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'ratchet' => ['ratchet'];
        yield 'suppress' => ['suppress'];
    }

    #[Test]
    #[DataProvider('modes')]
    public function itTightensEdgeCountsOnlyAfterMeasuringTheRepairAcrossTheRecordedScope(string $mode): void
    {
        $this->configure(denyInSubjects: true);
        $selection = ['--only-rule' => [self::CHANNEL, self::DENIED]];
        copy('src/Hidden.php', 'src/Other.php');
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $before = (string) file_get_contents(self::BASELINE);
        $entries = json_decode($before, true, flags: \JSON_THROW_ON_ERROR)['entries'][self::SUBJECT];
        self::assertEqualsCanonicalizing([self::CHANNEL, self::DENIED], array_column($entries, 'channel'));
        self::assertSame([2, 2], array_column($entries, 'count'));

        $narrow = [...$selection, 'paths' => [self::SOURCE]];
        self::assertSame([], $this->findings($this->execute(CheckCommand::class, $narrow)));
        $update = $this->execute(BaselineUpdateCommand::class, [...$narrow, '--force' => true]);
        self::assertStringContainsString('2 not compared', $update->getDisplay());
        self::assertSame(2, substr_count($update->getDisplay(), '(outside-coverage)'));
        self::assertSame($before, file_get_contents(self::BASELINE));
        self::assertSame([], $this->findings($this->execute(CheckCommand::class, $selection)));

        file_put_contents('qmx.yaml', "\nexclude: [{exact: 'src/Other.php'}]\n", \FILE_APPEND);
        $excluded = $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertSame(2, substr_count($excluded->getDisplay(), '(exclusions-differ)'));
        self::assertSame($before, file_get_contents(self::BASELINE));

        $this->configure(denyInSubjects: true);
        unlink('src/Other.php');
        $this->execute(BaselineUpdateCommand::class, $selection);
        $updated = json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($entries as $i => $entry) {
            self::assertSame($mode, $entry['mode'] ?? 'ratchet');
            self::assertSame([...$entry, 'count' => 1], $updated['entries'][self::SUBJECT][$i]);
        }
        $unchanged = $this->execute(BaselineUpdateCommand::class, [...$narrow, '--force' => true]);
        self::assertStringContainsString('2 unchanged', $unchanged->getDisplay());
    }

    #[Test]
    public function itExplainsUnequalCeilingsAtIdenticalLocationsByMeasuredViewOnly(): void
    {
        $baseline = $this->capture();
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; public Hidden $second; }');
        $occurrences = array_column($this->findings($this->check(exit: 2)), 'occurrence', 'view');
        foreach ($baseline['entries'][self::SUBJECT] as $i => $entry) {
            if ($entry['occurrence'] === $occurrences['roles']) {
                $baseline['entries'][self::SUBJECT][$i]['count'] = 2;
            }
        }
        file_put_contents(self::BASELINE, json_encode($baseline, \JSON_THROW_ON_ERROR));
        $display = $this->execute(BaselineExplainCommand::class)->getDisplay();
        self::assertStringContainsString('Subject: ' . self::SUBJECT, $display);
        foreach (['roles' => '2 occurrences (within accepted level)', 'subjects' => '1 occurrence (worsened)'] as $view => $limit) {
            self::assertStringContainsString(
                "Occurrence: {$occurrences[$view]}\n    View: {$view}\n    Reported at: src/Client.php:1, src/Client.php:1\n"
                . "    baseline:      accepted {$limit}\n    now:           2 occurrences",
                $display,
            );
        }

        $this->configure(exposeInRoles: true);
        $display = $this->execute(BaselineExplainCommand::class)->getDisplay();
        self::assertStringContainsString("Occurrence: {$occurrences['roles']}\n    baseline:      accepted 2 occurrences (stale)", $display);
        self::assertSame(1, substr_count($display, 'View: '));
        self::assertStringContainsString('View: subjects', $display);
    }

    #[Test]
    #[DataProvider('modes')]
    public function itRecordsTheReducedTargetPopulationWithoutAcceptingLaterGrowth(string $mode): void
    {
        $this->configure(denyInSubjects: true);
        $selection = ['--only-rule' => [self::CHANNEL, self::DENIED]];
        copy('src/Hidden.php', 'src/Other.php');
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $before = json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
        $entries = $before['entries'][self::SUBJECT];
        self::assertEqualsCanonicalizing([self::CHANNEL, self::DENIED], array_column($entries, 'channel'));
        self::assertSame([2, 2], array_column($entries, 'count'));

        file_put_contents('qmx.yaml', "\nexclude: [{exact: 'src/Other.php'}]\n", \FILE_APPEND);
        $record = $this->execute(BaselineUpdateCommand::class, [...$selection, '--record-exclusions' => true]);
        self::assertStringContainsString('2 re-recorded', $record->getDisplay());
        $after = json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['exact:src/Other.php'], $after['exclusions']['patterns']);
        foreach ($entries as $i => $entry) {
            self::assertSame($mode, $entry['mode'] ?? 'ratchet');
            self::assertSame([...$entry, 'count' => 1], $after['entries'][self::SUBJECT][$i]);
        }

        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; public Hidden $second; }');
        $visible = $this->findings($this->execute(CheckCommand::class, $selection, $mode === 'ratchet' ? 2 : 0));
        if ($mode === 'suppress') {
            self::assertSame([], $visible);
            return;
        }
        self::assertEqualsCanonicalizing([self::CHANNEL, self::CHANNEL, self::DENIED, self::DENIED], array_column($visible, 'channel'));
        foreach ($visible as $finding) {
            self::assertSame('worsened', $finding['baselineVerdict']);
            self::assertSame(1, $finding['acceptedLevel']['count']);
        }
    }

    #[Test]
    #[DataProvider('modes')]
    public function itKeepsTheOldEdgeLimitsWhenUnrelatedExclusionsAccompanyGrowth(string $mode): void
    {
        $this->configure(denyInSubjects: true);
        $selection = ['--only-rule' => [self::CHANNEL, self::DENIED]];
        file_put_contents('src/Other.php', '<?php namespace App; class Other {}');
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $before = json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; public Hidden $second; }');
        file_put_contents('qmx.yaml', "\nexclude: [{exact: 'src/Other.php'}]\n", \FILE_APPEND);

        $record = $this->execute(BaselineUpdateCommand::class, [...$selection, '--record-exclusions' => true]);
        self::assertStringContainsString('2 refused', $record->getDisplay());
        $after = json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['exact:src/Other.php'], $after['exclusions']['patterns']);
        self::assertSame($before['entries'], $after['entries']);
    }

    #[Test]
    public function itRefusesTheEntireWriteWhenOnlyTheDecreasingEdgeLacksWholeRunProof(): void
    {
        $this->configure(exposeInRoles: true);
        $selection = ['--only-rule' => [self::CHANNEL, 'complexity.ccn']];
        copy('src/Hidden.php', 'src/Other.php');
        $function = static fn(int $branches): string => '<?php function work($a) { ' . str_repeat('if ($a) { echo 1; } ', $branches) . '}';
        file_put_contents('src/Work.php', $function(20));
        $this->execute(BaselineGenerateCommand::class, $selection);
        $before = (string) file_get_contents(self::BASELINE);
        $entries = json_decode($before, true, flags: \JSON_THROW_ON_ERROR)['entries'];
        self::assertSame([2], array_column($entries[self::SUBJECT], 'count'));
        $occurrence = $entries[self::SUBJECT][0]['occurrence'];

        file_put_contents('src/Work.php', $function(16));
        file_put_contents('qmx.yaml', "\nexclude: [{exact: 'src/Other.php'}]\n", \FILE_APPEND);
        $record = $this->execute(BaselineUpdateCommand::class, [...$selection, '--record-exclusions' => true, '--include-generated' => true], 3);
        self::assertStringContainsString(
            'not compared  ' . self::SUBJECT . ' ' . self::CHANNEL . " [{$occurrence}] -> class:App\\Hidden (property_type) (metadata-unknown)",
            $record->getDisplay(),
        );
        self::assertStringContainsString('1 updated, 0 unchanged, 0 removed, 1 not compared, 0 refused, 0 skipped', $record->getDisplay());
        self::assertSame($before, file_get_contents(self::BASELINE));
    }

    #[Test]
    public function itDoesNotPublishARecapturedEdgeBesideAnUnavailableGroup(): void
    {
        copy('src/Hidden.php', 'src/Other.php');
        $this->capture();
        $before = file_get_contents(self::BASELINE);
        $this->configure(exposeInRoles: true);
        file_put_contents('qmx.yaml', "\nexclude: [{exact: 'src/Other.php'}]\n", \FILE_APPEND);
        $record = $this->execute(BaselineUpdateCommand::class, ['--record-exclusions' => true], 3);
        self::assertStringContainsString('1 re-recorded', $record->getDisplay());
        self::assertStringContainsString('1 refused', $record->getDisplay());
        self::assertSame($before, file_get_contents(self::BASELINE));
    }

    #[Test]
    public function itNeedsRunEvidenceForAbsenceEvenWhenTheSourceIsMeasured(): void
    {
        $this->capture();
        $before = file_get_contents(self::BASELINE);
        $this->configure(exposeInRoles: true);
        $narrow = $this->check(self::SOURCE);
        self::assertSame([], $this->findings($narrow));
        $counts = json_decode($narrow->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['baseline'];
        self::assertSame([
            'withinAccepted' => 1, 'worsened' => 0, 'stale' => 0, 'unmeasured' => 0,
            'outsideCoverage' => 1, 'notCompared' => 0, 'inert' => 0, 'reasons' => ['outside-coverage' => 1],
        ], $counts);
        unset($counts['reasons']);
        self::assertSame(2, array_sum($counts));
        self::assertStringContainsString("1 baseline entries lie outside this run's coverage: outside-coverage", $narrow->getErrorOutput());
        self::assertStringNotContainsString('stale', $narrow->getErrorOutput());
        $options = ['paths' => [self::SOURCE], '--force' => true];
        $cleanup = $this->execute(BaselineCleanupCommand::class, $options);
        self::assertStringContainsString('No entry is a removal candidate', $cleanup->getDisplay());
        $update = $this->execute(BaselineUpdateCommand::class, $options);
        self::assertStringContainsString('1 not compared', $update->getDisplay());
        self::assertSame($before, file_get_contents(self::BASELINE));

        $full = $this->check();
        self::assertSame([], $this->findings($full));
        self::assertStringContainsString('1 stale, 0 inert', $full->getErrorOutput());
        $cleanup = $this->execute(BaselineCleanupCommand::class);
        self::assertSame(1, substr_count($cleanup->getDisplay(), 'stale: nothing reported for this identity'));
        self::assertStringContainsString(self::SUBJECT, $cleanup->getDisplay());
    }

    #[Test]
    public function itNeitherAcceptsThePresentGroupNorRetiresTheAbsentOneOnIncompleteInput(): void
    {
        $this->capture();
        $before = file_get_contents(self::BASELINE);
        $this->configure(exposeInRoles: true);
        file_put_contents('src/Broken.php', '<?php class Broken {');
        $check = $this->check(exit: 4);
        $findings = $this->findings($check);
        self::assertCount(1, $findings);
        self::assertSame('subjects', $findings[0]['view']);
        self::assertSame('warning', $findings[0]['severity']);
        self::assertSame('not-compared', $findings[0]['baselineVerdict']);
        self::assertSame('analysis-incomplete', $findings[0]['baselineReason']);
        self::assertSame(1, $findings[0]['acceptedLevel']['count']);
        self::assertStringContainsString('1 baseline entries were not measured by this run: analysis-incomplete', $check->getErrorOutput());
        foreach ([BaselineCleanupCommand::class, BaselineUpdateCommand::class] as $command) {
            $this->execute($command, ['--force' => true], 4);
            self::assertSame($before, file_get_contents(self::BASELINE));
        }
    }

    #[Test]
    public function itAppliesOneInlineSelectorToBothViewsBeforeCapture(): void
    {
        file_put_contents(self::SOURCE, <<<'PHP'
            <?php namespace App;
            /** @qmx-ignore architecture.internal-access Temporary migration. */
            class Client { public Hidden $first; }
            PHP);
        self::assertSame([], $this->capture()['entries']);
        self::assertSame([], $this->findings($this->check()));
        $visible = $this->execute(CheckCommand::class, ['--no-suppression-annotations' => true]);
        self::assertEqualsCanonicalizing(['roles', 'subjects'], array_column($this->findings($visible), 'view'));
    }

    #[Test]
    public function itRefusesRefinementErrorsEvenWithMatchingSuppressEntries(): void
    {
        file_put_contents('qmx.yaml', <<<'YAML'

                combined:
                  refines: roles
                  layers:
                    - {name: both, patterns: ['App\**']}
            YAML, \FILE_APPEND);
        $baseline = $this->capture();
        self::assertSame([self::SUBJECT], array_keys($baseline['entries']));
        $errors = $this->findings($this->check(exit: 2));
        self::assertCount(2, $errors);
        self::assertCount(2, array_unique(array_column($errors, 'occurrence')));
        foreach ($errors as $error) {
            self::assertSame('architecture.view-refinement', $error['channel']);
            self::assertSame('combined', $error['view']);
            self::assertSame('error', $error['severity']);
            $baseline['entries']['project:'][] = [
                'channel' => $error['channel'],
                'occurrence' => $error['occurrence'],
                'count' => 1,
                'mode' => 'suppress',
            ];
        }
        file_put_contents(self::BASELINE, json_encode($baseline, \JSON_THROW_ON_ERROR));
        $check = $this->check(exit: 2);
        self::assertSame($errors, $this->findings($check));
        self::assertStringContainsString('0 stale, 2 inert', $check->getErrorOutput());
        $cleanup = $this->execute(BaselineCleanupCommand::class);
        self::assertSame(2, substr_count($cleanup->getDisplay(), 'channel reports a configuration error'));
    }

    #[Test]
    #[DataProvider('modes')]
    public function itRequiresACertainReturnPathBeforeRetiringCycleEdges(string $mode): void
    {
        $selection = ['--only-rule' => [self::CYCLE]];
        $this->configureReturnPath();
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $before = (string) file_get_contents(self::BASELINE);
        $entries = json_decode($before, true, flags: \JSON_THROW_ON_ERROR)['entries'];
        self::assertCount(2, $entries);
        self::assertSame(self::CYCLE, $entries[self::SUBJECT][0]['channel']);

        $this->configureReturnPath(' extends \Vendor\Missing');
        $update = $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertStringContainsString('2 not compared', $update->getDisplay());
        self::assertStringContainsString('analysis-incomplete', $update->getDisplay());
        $explain = $this->execute(BaselineExplainCommand::class, $selection);
        self::assertStringContainsString('outside this run\'s coverage (analysis is incomplete)', $explain->getDisplay());
        $cleanup = $this->execute(BaselineCleanupCommand::class, $selection);
        self::assertStringNotContainsString('stale: nothing reported for this identity', $cleanup->getDisplay());
        $accept = $this->execute(BaselineUpdateCommand::class, [...$selection, '--accept-new' => [self::CYCLE]]);
        self::assertStringContainsString('analysis-incomplete', $accept->getDisplay());
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--force' => true], 4);
        $this->execute(BaselineUpdateCommand::class, [...$selection, '--record-exclusions' => true, '--include-generated' => true], 3);
        self::assertSame($before, file_get_contents(self::BASELINE));

        unlink('src/Back.php');
        $repaired = $this->execute(BaselineCleanupCommand::class, $selection);
        self::assertSame(2, substr_count($repaired->getDisplay(), 'stale: nothing reported for this identity'));
    }

    #[Test]
    #[DataProvider('modes')]
    public function itKeepsTheVisibleCycleCountUntilAllReturnPathsAreMeasured(string $mode): void
    {
        $selection = ['--only-rule' => [self::CYCLE]];
        $this->configureReturnPath();
        file_put_contents('src/Hidden.php', '<?php namespace App; class Hidden { public Client $client; }');
        file_put_contents(self::SOURCE, <<<'PHP'
            <?php namespace App;
            class Client {
                public Hidden $first;
                public Hidden $second;
            }
            PHP);
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $count = static fn(): int => json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR)['entries'][self::SUBJECT][0]['count'];
        self::assertSame(2, $count());

        // Hidden still closes the cycle, but the independent Back transition is uncertain.
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public Hidden $first; }');
        $this->configureReturnPath(' extends \Vendor\Missing');
        $update = $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertStringContainsString('analysis-incomplete', $update->getDisplay());
        self::assertSame(2, $count());

        $this->configureReturnPath();
        $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertSame(1, $count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function itKeepsTheFileCeilingWhenOneUnusedDirectiveCannotBeJudged(string $mode): void
    {
        $selection = ['--only-rule' => [self::CYCLE, self::DENIED, 'annotation.unused-directive']];
        $this->configureReturnPath();
        unlink('src/Back.php');
        file_put_contents(self::SOURCE, <<<'PHP'
            <?php namespace App;
            /**
             * @qmx-ignore architecture.group-cycle
             * @qmx-ignore architecture.layer-violation
             */
            class Client { public Hidden $first; }
            PHP);
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $before = (string) file_get_contents(self::BASELINE);
        $entries = json_decode($before, true, flags: \JSON_THROW_ON_ERROR)['entries'];
        self::assertCount(1, $entries);
        [$entry] = array_values($entries)[0];
        self::assertSame('annotation.unused-directive', $entry['channel']);
        self::assertSame(2, $entry['count']);

        $filtered = ['--only-rule' => [self::DENIED, 'annotation.unused-directive']];
        $this->execute(BaselineUpdateCommand::class, $filtered);
        self::assertSame($before, file_get_contents(self::BASELINE));
        $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertSame($before, file_get_contents(self::BASELINE));

        $this->configureReturnPath(' extends \Vendor\Missing');
        $update = $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertStringContainsString('analysis-incomplete', $update->getDisplay());
        self::assertSame($before, file_get_contents(self::BASELINE));
        file_put_contents(self::SOURCE, str_replace(' * @qmx-ignore architecture.layer-violation', '', (string) file_get_contents(self::SOURCE)));
        $absent = $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertStringContainsString('analysis-incomplete', $absent->getDisplay());
        self::assertSame($before, file_get_contents(self::BASELINE));
        $cleanup = $this->execute(BaselineCleanupCommand::class, $filtered);
        self::assertStringNotContainsString('stale: nothing reported for this identity', $cleanup->getDisplay());
        file_put_contents('qmx.yaml', str_replace("'group-*': ['group-*']", 'group-client: []', (string) file_get_contents('qmx.yaml')));
        $this->execute(BaselineUpdateCommand::class, $selection);
        $after = json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, array_values($after['entries'])[0][0]['count']);
    }

    #[Test]
    #[DataProvider('modes')]
    public function itCanRetireCyclesWhenAllViewsProveAcyclicityDespiteUncertainAssignments(string $mode): void
    {
        $selection = ['--only-rule' => [self::CYCLE]];
        $this->configureReturnPath();
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--mode' => $mode]);
        $before = file_get_contents(self::BASELINE);
        $this->configureReturnPath(' extends \Vendor\Missing');
        $body = substr((string) file_get_contents('qmx.yaml'), \strlen("architecture:\n"));
        $exact = str_replace("'group-*': ['group-*']", 'group-client: [group-library]', $body);
        $views = "architecture:\n  views:\n    default:\n" . self::indentView($exact);
        file_put_contents('qmx.yaml', $views . "\n    uncertain:\n" . self::indentView($body));
        $update = $this->execute(BaselineUpdateCommand::class, $selection);
        self::assertStringContainsString('2 not compared', $update->getDisplay());
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--force' => true], 4);
        self::assertSame($before, file_get_contents(self::BASELINE));

        file_put_contents('qmx.yaml', $views);
        $cleanup = $this->execute(BaselineCleanupCommand::class, $selection);
        self::assertSame(2, substr_count($cleanup->getDisplay(), 'stale: nothing reported for this identity'));
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--force' => true]);
        self::assertSame([], json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR)['entries']);
    }

    #[Test]
    public function itExcludesImpossibleTransitionsEvenWhenTheOppositeEndIsUncertain(): void
    {
        $selection = ['--only-rule' => [self::CYCLE]];
        $this->configureReturnPath();
        file_put_contents('src/Back.php', '<?php namespace App; class Back extends \Vendor\Missing {}');
        $this->execute(BaselineGenerateCommand::class, $selection);
        unlink('src/Back.php');
        file_put_contents('qmx.yaml', str_replace('  allow:', <<<'YAML'
                - {name: vendor, match: all, patterns: ['Vendor\**'], attributes: ['Vendor\Marker']}
              allow:
            YAML, (string) file_get_contents('qmx.yaml')));
        file_put_contents(self::SOURCE, '<?php namespace Other; class Client { public \Vendor\Missing $value; }');
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--force' => true]);
        file_put_contents(self::SOURCE, '<?php namespace App; class Client { public \Vendor\Missing $value; }');
        $this->execute(BaselineGenerateCommand::class, [...$selection, '--force' => true], 4);
    }

    private static function indentView(string $body): string
    {
        return '    ' . str_replace("\n", "\n    ", $body);
    }

    private function configureReturnPath(string $inheritance = ''): void
    {
        file_put_contents('src/Back.php', '<?php namespace App; class Back' . $inheritance . ' { public Client $client; }');
        file_put_contents('qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - {name: group-client, patterns: ['App\Client']}
                - name: group-library
                  patterns: ['App\Hidden', 'App\Back']
                  exclude:
                    extends: ['Vendor\Base']
              allow:
                'group-*': ['group-*']
            YAML);
    }

    private function configure(bool $exposeInRoles = false, bool $denyInSubjects = false): void
    {
        $exposes = $exposeInRoles ? "['App\\Hidden']" : '[]';
        $allowed = $denyInSubjects ? '[]' : '[library]';
        file_put_contents('qmx.yaml', <<<YAML
            architecture:
              views:
                roles:
                  layers:
                    - {name: caller, patterns: ['App\\Client']}
                    - {name: library, patterns: ['App\\Hidden'], exposes: {$exposes}}
                  allow: {caller: [library]}
                subjects:
                  layers:
                    - {name: caller, patterns: ['App\\Client']}
                    - {name: library, patterns: ['App\\Hidden'], exposes: []}
                  allow: {caller: {$allowed}}
            YAML);
    }

    /** @return array{entries: array<string, list<array<string, mixed>>>} */
    private function capture(): array
    {
        $this->execute(BaselineGenerateCommand::class);
        return json_decode((string) file_get_contents(self::BASELINE), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function check(string $path = 'src', int $exit = 0): CommandTester
    {
        return $this->execute(CheckCommand::class, ['paths' => [$path]], $exit);
    }

    /** @return list<array<string, mixed>> */
    private function findings(CommandTester $check): array
    {
        return json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['violations'];
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $options
     */
    private function execute(string $class, array $options = [], int $exit = 0): CommandTester
    {
        $command = (new ContainerFactory())->create()->get($class);
        \assert($command instanceof Command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => ['src'],
            '--only-rule' => [self::CHANNEL],
            '--workers' => '0',
            '--no-cache' => true,
            '--no-progress' => true,
            ...match ($class) {
                CheckCommand::class => ['--baseline' => self::BASELINE, '--format' => 'json'],
                BaselineExplainCommand::class => ['--baseline' => self::BASELINE, 'subject' => self::SUBJECT],
                default => ['baseline' => self::BASELINE],
            },
            ...$options,
        ], ['capture_stderr_separately' => true]);
        self::assertSame($exit, $tester->getStatusCode(), $tester->getErrorOutput() . $tester->getDisplay());
        return $tester;
    }
}
