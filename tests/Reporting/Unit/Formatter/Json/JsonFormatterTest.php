<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Json;

use DateTimeImmutable;
use DateTimeInterface;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\HealthScoreDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\WorstClassDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Offender\WorstOffender;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\DecompositionItem;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthMetricCatalog;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender\WorstOffenderEvidence;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue;
use Qualimetrix\Analysis\Finding\Contract\Cycle\CycleExplanationInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\ResolvedRuleOptions;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Population\PolicyLedger;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionObligations;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionUseOptions;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Formatting\ReportRunFacts;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Contract\Report\ReportHealth;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\DrillDown\FindingFilter;
use Qualimetrix\Reporting\DrillDown\OutOfScopeFindings;
use Qualimetrix\Reporting\FindingProjection\Contract\ChangedSites;
use Qualimetrix\Reporting\Formatter\Json\JsonFindingSection;
use Qualimetrix\Reporting\Formatter\Json\JsonFormatter;
use Qualimetrix\Reporting\Formatter\Json\JsonHealthSection;
use Qualimetrix\Reporting\Formatter\Json\JsonOffenderSection;
use Qualimetrix\Reporting\Formatter\Prose\GlyphMode;
use Qualimetrix\Reporting\Formatter\Prose\ProseText;
use Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator;
use Qualimetrix\Reporting\Health\HealthScoreResolver;
use Qualimetrix\Reporting\ReportBuilder;
use Qualimetrix\Reporting\ReportSelection;
use Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(JsonFormatter::class)]
final class JsonFormatterTest extends TestCase
{
    private JsonFormatter $formatter;

    protected function setUp(): void
    {
        $hintProvider = new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression()));
        $definitionCatalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $namespaceDrillDown = new HealthScoreDrillDown($definitionCatalog, new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression()));
        $worstClassDrillDown = new WorstClassDrillDown();
        $findingFilter = new FindingFilter();
        $remediationTimeRegistry = new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), StubRemediationMinutes::withRealValues());
        $this->formatter = new JsonFormatter(
            new DebtCalculator($remediationTimeRegistry),
            new JsonHealthSection(new HealthScoreResolver($namespaceDrillDown)),
            new JsonOffenderSection($worstClassDrillDown, $findingFilter),
            new JsonFindingSection(
                new \Qualimetrix\Reporting\Publication\Structured\FindingRecord($remediationTimeRegistry),
            ),
        );
    }

    #[Test]
    public function itKeepsAllPolicyBreachesAndReasonsOutsideTheViolationLimit(): void
    {
        $first = self::finding(Location::none(), SymbolPath::forNamespace('A'), 'architecture.coverage-gap', 'architecture.coverage-gap', 'First breach', Severity::Error);
        $second = self::finding(Location::none(), SymbolPath::forNamespace('B'), 'architecture.coverage-gap', 'architecture.coverage-gap', 'Second breach', Severity::Error);
        $item = new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation('fixture', 'audit', $first->channel(), $first->level(), 'Audit');
        $ledger = new \Qualimetrix\Analysis\Finding\Population\PolicyLedger(new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage(['project.yaml'], [[
            'obligation' => $item, 'state' => 'unjudged', 'reasons' => ['No answer'], 'breaches' => [],
        ]]), static fn(): bool => true);
        $ledger->enterValidator('fixture', [$first->code]);
        $ledger->record('fixture', 'audit', ['Missing A', 'Missing B'], [$first, $second], null);
        $ledger->verifyValidator([$second, $first]);
        $population = \Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation::empty()->withPolicy($ledger->freeze());
        $report = ReportBuilder::create()->population($population)->addFindings([$first, $second])->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext(options: ['violations' => '1']))->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $data['violations']);
        self::assertSame(1, $data['policy']['unjudged']);
        $row = $data['policy']['obligations'][0];
        self::assertArrayNotHasKey('evidence', $row);
        self::assertSame(['Missing A', 'Missing B'], $row['reasons']);
        self::assertSame([$first->getFingerprint(), $second->getFingerprint()], array_column($row['breaches'], 'reference'));
        $text = implode("\n", \Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator::lines($report));
        self::assertSame(4, substr_count($text, $item->describe()));
        foreach (['project.yaml', 'unjudged: 1', 'Missing A', 'Missing B', 'First breach', 'Second breach'] as $detail) {
            self::assertStringContainsString($detail, $text);
        }
    }

    #[Test]
    public function itPrintsTheRootLabelOnceAndEscapesEveryPolicyLineWithoutChangingJson(): void
    {
        $path = "src\u{202e}abc\u{2028}def";
        $label = str_repeat('layer', 1000);
        $item = new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation(
            'architecture.layer-declaration',
            $path,
            new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('architecture.required-root'),
            \Qualimetrix\Core\Symbol\SymbolLevel::Project,
            "$path: $label",
        );
        $entry = ['view' => 'api', 'root' => $path, 'file' => "$path/A.php", 'reason' => 'generated', 'source' => 'rules.yaml', 'status' => 'active'];
        $policy = new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage(["project\u{0085}.yaml"], [[
            'obligation' => $item, 'state' => 'unjudged', 'reasons' => ["missing\u{2029}", "unknown\t"], 'outside' => 1,
            'breaches' => [['reference' => 'ref', 'channel' => $item->channel->code, 'message' => "denied\e", 'path' => $path, 'line' => null]],
            'evidence' => array_fill(0, 100, $entry),
        ]]);
        $report = ReportBuilder::create()->population(\Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation::empty()->withPolicy($policy))->build();
        $lines = \Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator::lines($report);
        self::assertCount(105, $lines);
        $text = implode('', $lines);
        self::assertSame(1, substr_count($text, $label));
        self::assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $text);
        foreach (['project%C2%85.yaml', 'src%E2%80%AEabc%E2%80%A8def', 'missing%E2%80%A9', 'unknown%09', 'denied%1B'] as $detail) {
            self::assertStringContainsString($detail, $text);
        }
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($path, $data['policy']['obligations'][0]['key']);
        self::assertSame($entry, $data['policy']['obligations'][0]['evidence'][99]);
    }

    #[Test]
    public function itPublishesPolicyEvidenceWithoutBreachesAndEscapesControlsInProse(): void
    {
        $finding = self::finding(Location::none(), SymbolPath::forNamespace('A'), 'architecture.coverage-gap', 'architecture.coverage-gap', 'Fixture', Severity::Error);
        $item = new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation('fixture', 'audit', $finding->channel(), $finding->level(), 'Audit');
        $ledger = new \Qualimetrix\Analysis\Finding\Population\PolicyLedger(new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage(['project.yaml'], [[
            'obligation' => $item, 'state' => 'unjudged', 'reasons' => ['No answer'], 'breaches' => [],
        ]]), static fn(): bool => true);
        $entry = ['view' => 'api', 'root' => 'lib', 'file' => 'lib/Café.php', 'reason' => "generated\n\x1b[31m", 'source' => "rules\u{2028}.yaml", 'status' => 'active'];
        $evidence = [$entry, [...$entry, 'file' => 'lib/B.php']];
        $ledger->enterValidator('fixture', [$finding->code]);
        $ledger->record('fixture', 'audit', [], [], null, evidence: $evidence);
        $ledger->verifyValidator([]);
        $population = \Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation::empty()->withPolicy($ledger->freeze());
        $report = ReportBuilder::create()->population($population)->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext(options: ['violations' => '1']))->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['policy']['evaluated']);
        self::assertSame($evidence, $data['policy']['obligations'][0]['evidence']);
        $lines = \Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator::lines($report);
        self::assertCount(3, $lines);
        foreach (['api', 'lib/Café.php', 'generated%0A%1B[31m', 'rules%E2%80%A8.yaml', 'active'] as $detail) {
            self::assertStringContainsString($detail, $lines[1]);
        }
        self::assertStringContainsString('lib/B.php', $lines[2]);
    }

    #[Test]
    public function itKeepsTheOriginalAndReplacementReserveDistinctAcrossSelection(): void
    {
        $pair = ['from' => 'client', 'to' => 'api'];
        $reserve = $pair + ['category' => 'directions'];
        $document = ArchitectureDocument::compose(
            ArchitectureDocument::fileLayer([
                'layers' => [['name' => 'client', 'patterns' => ['Client']], ['name' => 'api', 'patterns' => ['Api']]],
                'allow' => ['client' => ['api']], 'required_roots' => ['src' => ['client']],
            ], '/project/grants.yaml'),
            ArchitectureDocument::fileLayer(['require_use' => [
                'directions' => [$pair + ['roots' => ['src']]],
                'reserves' => [$reserve + ['reason' => "Original\nwindow"]],
            ]], '/project/selection.yaml'),
            ArchitectureDocument::presetLayer(['require_use' => [
                'reserves' => [$reserve + ['reason' => 'Replacement']],
            ]], 'local'),
        );
        $project = $document->projectPolicy()->get('architecture');
        $active = $document->get('architecture');
        $items = DirectionObligations::resolve($project, $active, null);
        $options = new ResolvedRuleOptions(['architecture.direction-use' => new DirectionUseOptions(true, $items)], []);
        $seed = $options->policySeed(static fn(): null => null);
        self::assertNotNull($seed);
        $ledger = new PolicyLedger($seed, static fn(): bool => true);
        $ledger->enterValidator($items[1]->owner, [$items[1]->channel->code]);
        $ledger->record($items[1]->owner, $items[1]->key, [], [], null);
        $ledger->verifyValidator([]);
        $report = ReportBuilder::create()->population(JudgedPopulation::empty()->withPolicy($ledger->freeze()))->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, flags: \JSON_THROW_ON_ERROR);
        [$original, $local] = $data['policy']['obligations'];
        self::assertSame(1, $data['policy']['required']);
        self::assertSame(1, $data['policy']['skipped']);
        self::assertSame(0, $data['policy']['evaluated']);
        self::assertSame('skipped', $original['state']);
        self::assertStringContainsString('changed require_use', $original['reasons'][0]);
        self::assertSame("Original\nwindow", $original['declaration']['reserve']);
        self::assertStringStartsWith('selection.yaml ', $original['declaration']['reserveSource']);
        self::assertStringStartsWith('grants.yaml ', $original['declaration']['grantSource']);
        self::assertArrayNotHasKey('evidence', $original);
        self::assertSame('local:' . $original['key'], $local['key']);
        self::assertSame('evaluated', $local['state']);
        self::assertArrayNotHasKey('declaration', $local);
        $text = implode("\n", RuleAbstentionNarrator::lines($report));
        self::assertStringContainsString('reserve: Original%0Awindow; reserve source: selection.yaml', $text);
        self::assertStringNotContainsString('Replacement', $text);
        $onlyLocal = DirectionObligations::resolve(null, $active, null);
        self::assertSame($items[1]->directionDeclaration, $onlyLocal[0]->directionDeclaration);
        self::assertSame('Replacement', $onlyLocal[0]->directionDeclaration['reserve'] ?? null);
        self::assertStringStartsWith('local ', $onlyLocal[0]->directionDeclaration['reserveSource'] ?? '');
    }

    #[Test]
    public function itCopiesDeclarationFieldsAndBoundsOnlyLongDirectionSelectionReasons(): void
    {
        $code = 'architecture.direction-use';
        $root = 'src';
        $kind = 'new';
        $source = "policy\xFF.yaml";
        $reserve = str_repeat('r', 257);
        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel($code);
        $level = \Qualimetrix\Core\Symbol\SymbolLevel::Project;
        $item = new PolicyObligation($code, 'original', $channel, $level, 'Original', directionDeclaration: [
            'category' => 'directions', 'view' => 'api', 'from' => 'Client', 'to' => 'Service',
            'roots' => [&$root], 'relations' => [&$kind], 'source' => &$source,
            'grantSource' => 'base.yaml', 'reserveSource' => 'reason.yaml', 'reserve' => &$reserve,
        ]);
        $root = $kind = $source = $reserve = 'changed';
        $plain = new PolicyObligation($code, 'plain', $channel, $level, 'Plain');
        $options = new ResolvedRuleOptions([$code => new DirectionUseOptions(true, [$item, $plain])], []);
        foreach ([256, 257] as $bytes) {
            $cause = str_repeat("\x01", $bytes);
            $seed = $options->policySeed(static fn(): string => $cause);
            self::assertNotNull($seed);
            $report = ReportBuilder::create()->population(JudgedPopulation::empty()->withPolicy($seed))->build();
            $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, flags: \JSON_THROW_ON_ERROR);
            [$row, $other] = $data['policy']['obligations'];
            self::assertSame([$cause], $other['reasons']);
            self::assertArrayNotHasKey('declaration', $other);
            self::assertSame(['src'], $row['declaration']['roots']);
            self::assertSame(['new'], $row['declaration']['relations']);
            self::assertSame('policy%FF.yaml', $row['declaration']['source']);
            self::assertSame(str_repeat('r', 257), $row['declaration']['reserve']);
            self::assertSame(1, $data['invalidUtf8Replaced']);
            if ($bytes === 256) {
                self::assertSame([$cause], $row['reasons']);
            } else {
                self::assertStringContainsString('notRun', $row['reasons'][0]);
                self::assertLessThan(256, \strlen($row['reasons'][0]));
            }
            self::assertLessThan(4096, \strlen(json_encode($row, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)));
        }
    }

    #[Test]
    public function itFreezesDirectionSitesAndOriginsBeforePublishingGroupedReports(): void
    {
        $code = 'architecture.direction-use';
        $breach = self::finding(Location::none(), SymbolPath::forProject(), $code, $code, 'Stale reserve', Severity::Error);
        $item = new PolicyObligation($code, 'pair', $breach->channel(), $breach->level(), 'Client direction');
        $ledger = new PolicyLedger(new PolicyCoverage(['project.yaml'], [[
            'obligation' => $item, 'state' => 'unjudged', 'reasons' => ['Pending'], 'breaches' => [],
        ]]), static fn(): bool => true);
        $root = 'src';
        $relation = 'phpdoc';
        $reserve = "Future\nAPI";
        $omitted = 'dynamic calls';
        $path = "src/\xFF.php";
        $line = 42;
        $entry = [
            'category' => 'directions', 'view' => 'api', 'from' => 'Client', 'to' => 'Service',
            'roots' => [&$root, 'shared'], 'relations' => [&$relation], 'source' => 'policy.yaml',
            'grantSource' => 'base.yaml', 'reserveSource' => 'reserves.yaml', 'reserve' => &$reserve,
            'omissions' => [&$omitted], 'status' => 'witnessed', 'partialRanking' => true,
            'site' => ['declaration' => 'Client\\A', 'target' => 'Service\\B', 'file' => &$path, 'line' => &$line, 'kind' => 'phpdoc'],
        ];
        $ledger->enterValidator($code, [$code]);
        $ledger->record($code, 'pair', [], [$breach], null, evidence: [&$entry]);
        $ledger->verifyValidator([$breach]);
        $root = $relation = $reserve = $omitted = $path = 'changed';
        $line = 99;
        $policy = $ledger->freeze();
        $entry['from'] = 'changed';
        self::assertTrue($policy->complete);
        $report = ReportBuilder::create()->population(JudgedPopulation::empty()->withPolicy($policy))->addFindings([$breach])->build();
        $formatted = $this->formatter->format($report, new FormatterContext(groupBy: GroupBy::Rule, options: ['violations' => '0']));
        $data = json_decode($formatted->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([], $data['violations']);
        self::assertSame(1, $data['invalidUtf8Replaced']);
        $row = $data['policy']['obligations'][0];
        self::assertSame('evaluated', $row['state']);
        self::assertSame([], $row['reasons']);
        self::assertSame('Stale reserve', $row['breaches'][0]['message']);
        self::assertSame([[
            'category' => 'directions', 'view' => 'api', 'from' => 'Client', 'to' => 'Service',
            'roots' => ['src', 'shared'], 'relations' => ['phpdoc'], 'source' => 'policy.yaml',
            'grantSource' => 'base.yaml', 'reserveSource' => 'reserves.yaml', 'reserve' => "Future\nAPI",
            'omissions' => ['dynamic calls'], 'status' => 'witnessed', 'partialRanking' => true,
            'site' => ['declaration' => 'Client\\A', 'target' => 'Service\\B', 'file' => 'src/%FF.php', 'line' => 42, 'kind' => 'phpdoc'],
            'scope' => 'internal-static',
        ]], $row['evidence']);
        $text = ProseText::publish(implode("\n", RuleAbstentionNarrator::lines($report)), GlyphMode::Unicode);
        self::assertSame(1, $text->escapedStrings);
        self::assertSame(1, substr_count($text->body, $item->describe()));
        foreach (['Stale reserve', 'witnessed', 'Client -> Service', 'internal static references', 'src, shared', 'relations: phpdoc',
            'policy.yaml', 'base.yaml', 'reserves.yaml', 'Future%0AAPI', 'dynamic calls', 'partial ranking',
            'Client\\A -> Service\\B at src/%FF.php:42 (phpdoc)'] as $detail) {
            self::assertStringContainsString($detail, $text->body);
        }
    }

    #[Test]
    public function itRetainsKnownBreachesAlongsideUnknownDirectionsAndSeparatesLocalAnswers(): void
    {
        $code = 'architecture.direction-use';
        $breach = self::finding(Location::none(), SymbolPath::forProject(), $code, $code, 'Stale reserve', Severity::Error);
        $project = new PolicyObligation($code, 'pair', $breach->channel(), $breach->level(), 'Original');
        $local = new PolicyObligation($code, 'local', $breach->channel(), $breach->level(), 'Replacement', true);
        $ledger = new PolicyLedger(new PolicyCoverage(['project.yaml'], [
            ['obligation' => $project, 'state' => 'unjudged', 'reasons' => ['Pending'], 'breaches' => []],
            ['obligation' => $local, 'state' => 'unjudged', 'reasons' => ['Pending'], 'breaches' => []],
        ]), static fn(): bool => true);
        $entry = [
            'category' => 'directions', 'view' => 'api', 'from' => 'Client', 'to' => 'Service',
            'roots' => ['src'], 'relations' => null, 'source' => 'project.yaml', 'grantSource' => 'base.yaml',
            'reserveSource' => 'reserve.yaml', 'reserve' => 'Future API', 'omissions' => [],
            'status' => 'unknown', 'partialRanking' => false, 'site' => null,
        ];
        $reason = 'Site exceeds budget';
        $ledger->enterValidator($code, [$code]);
        $ledger->record($code, 'pair', [&$reason], [$breach], null, evidence: [$entry]);
        $ledger->record($code, 'local', [], [], null, evidence: [[...$entry, 'status' => 'exempt', 'source' => 'local.yaml']]);
        $ledger->verifyValidator([$breach]);
        $reason = 'changed';
        $report = ReportBuilder::create()->population(JudgedPopulation::empty()->withPolicy($ledger->freeze()))->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['policy']['unjudged']);
        self::assertSame(0, $data['policy']['evaluated']);
        [$first, $second] = $data['policy']['obligations'];
        self::assertSame(['Site exceeds budget'], $first['reasons']);
        self::assertSame('Stale reserve', $first['breaches'][0]['message']);
        self::assertSame([$entry + ['scope' => 'internal-static']], $first['evidence']);
        self::assertTrue($second['local']);
        self::assertSame('exempt', $second['evidence'][0]['status']);
        $text = implode("\n", RuleAbstentionNarrator::lines($report));
        self::assertSame(1, substr_count($text, $project->describe()));
        foreach (['unjudged: Site exceeds budget', 'Stale reserve', 'evidence: unknown', 'Future API', 'relations: all',
            'Local ' . $local->describe(), 'evidence: exempt', 'local.yaml'] as $detail) {
            self::assertStringContainsString($detail, $text);
        }
        self::assertStringNotContainsString('site:', $text);
        self::assertStringNotContainsString('partial ranking', $text);
    }

    #[Test]
    public function itExpandsCycleAdviceOnlyForPublishedRecords(): void
    {
        $cycle = self::createStub(CycleExplanationInterface::class);
        $cycle->method('label')->willReturn('A -> B: 3 pairs.');
        $cycle->method('heading')->willReturn('View roles: A, B.');
        $cycle->method('individualAdvice')->willReturn('Return via B.php:2.');
        $cycle->method('sharedAdvice')->willReturn('');
        $hidden = $this->createMock(CycleExplanationInterface::class);
        $hidden->expects(self::never())->method('individualAdvice');
        $hidden->expects(self::never())->method('heading');
        $findings = [];
        foreach (['A' => $hidden, 'Z' => $cycle] as $class => $advice) {
            $findings[] = self::finding(
                new Location(RelativePath::fromString($class . '.php'), 7, precise: true),
                SymbolPath::forClass('App', $class),
                'architecture.layer-violation',
                'architecture.layer-violation',
                'Denied ' . $class,
                Severity::Warning,
                recommendation: $advice,
                occurrenceKey: OccurrenceKey::semantic('fixture', ['view' => 'roles']),
            );
        }
        $report = ReportBuilder::create()->addFindings($findings)->build()->withHealth(new ReportHealth(topIssues: [
            new RankedIssue($findings[1], 50, null, 15, 2),
            new RankedIssue($findings[0], 10, null, 15, 1),
        ]));
        $context = new FormatterContext(groupBy: GroupBy::File, detailLimit: 1, topIssuesLimit: 1);
        $data = json_decode($this->formatter->format($report, $context)->body, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(2, $data['violationsMeta']['total']);
        self::assertSame(1, $data['violationsMeta']['shown']);
        self::assertCount(1, $data['topIssues']);
        foreach ([$data['violations'][0], $data['topIssues'][0], $data['violationGroups']['Z.php']['violations'][0]] as $record) {
            self::assertSame('Denied Z', $record['message']);
            self::assertSame('roles', $record['view']);
            self::assertSame('A -> B: 3 pairs. View roles: A, B. Return via B.php:2.', $record['recommendation']);
            self::assertArrayNotHasKey('cycle', $record);
        }
    }

    #[Test]
    public function itCarriesFileNamespacesIntoViolationsGroupsAndRankedRecords(): void
    {
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository();
        $file = RelativePath::fromString('src/Multi.php');
        foreach (['Shop', 'Other'] as $namespace) {
            $repository->addSubject(\Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(
                SymbolPath::forClass($namespace, 'Marker'),
                $file,
                \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0),
            )), new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag(), $file, 1);
        }
        $finding = self::finding(new Location($file, 7), SymbolPath::forFile($file), 'duplication.clone', 'duplication.clone', 'Physical copy', Severity::Warning);
        $index = \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($repository);
        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::exact('Shop'), groupBy: GroupBy::NamespaceName);
        $selected = (new \Qualimetrix\Reporting\DrillDown\FindingFilter())->filterFindings([$finding], $context, $index);
        $ranked = new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($finding, 10, null, 5, 3);
        $report = new Report(
            fileNamespaces: $index,
            findings: $selected,
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
            metrics: $repository,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(topIssues: [$ranked]),
        );
        $data = json_decode($this->formatter->format($report, $context)->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['summary']['violationCount']);
        self::assertSame(['Other, Shop'], array_keys($data['violationGroups']));
        foreach ([$data['violations'][0], $data['topIssues'][0], $data['violationGroups']['Other, Shop']['violations'][0]] as $record) {
            self::assertNull($record['view']);
            self::assertNull($record['namespace']);
            self::assertSame(['Other', 'Shop'], $record['namespaces']);
            self::assertSame($finding->subject->toCanonical(), $record['subject']);
        }
    }

    #[Test]
    public function itRepairsBinaryPopulationExamplesOnlyAtPublication(): void
    {
        $trace = new \Qualimetrix\Analysis\Finding\Population\PopulationTrace();
        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('complexity.ccn');
        for ($ordinal = 0; $ordinal < 6; ++$ordinal) {
            $trace->record(
                'complexity.ccn',
                $channel,
                \Qualimetrix\Core\Symbol\SymbolLevel::Callable,
                \Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity::selector("member:$ordinal:\xFF", 'callable'),
                'callable-value',
                'Missing publication.',
            );
        }
        $population = $trace->freeze();
        self::assertSame("member:0:\xFF", $population->abstentions()[0]->examples[0]);
        $report = ReportBuilder::create()->population($population)->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(6, $data['abstentions'][0]['count']);
        self::assertSame(['member:0:%FF', 'member:1:%FF', 'member:2:%FF', 'member:3:%FF', 'member:4:%FF'], $data['abstentions'][0]['examples']);
        self::assertSame(5, $data['invalidUtf8Replaced']);
        self::assertSame("member:0:\xFF", $population->abstentions()[0]->examples[0]);
    }

    #[Test]
    public function itPublishesUnjudgedPopulationOnAnEmptyFindingReportWithoutAFailure(): void
    {
        $trace = new \Qualimetrix\Analysis\Finding\Population\PopulationTrace();
        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('complexity.ccn');
        $trace->record(
            'complexity.ccn',
            $channel,
            \Qualimetrix\Core\Symbol\SymbolLevel::Callable,
            \Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity::occurrence('missing<&>', 0, 'callable'),
            'callable-value',
            'Missing <value> & publication.',
        );
        $report = ReportBuilder::create()->population($trace->freeze())->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([['producer' => 'complexity.ccn', 'channel' => 'complexity.ccn', 'level' => 'callable',
            'gate' => 'callable-value', 'reason' => 'Missing <value> & publication.', 'unit' => 'callable',
            'count' => 1, 'examples' => ['["missing<&>",0]'], 'dataGap' => true]], $data['abstentions']);
        self::assertSame([], $data['violations']);
        self::assertSame(0, $data['summary']['errorCount']);
        self::assertSame([], $data['computedMetricOutcomes']);
        self::assertArrayNotHasKey('metrics', $data);
        self::assertArrayNotHasKey('metricsNotCollectedReason', $data);

        $empty = $report->withHealth(new ReportHealth(metricsNotCollectedReason: 'only architecture rules were selected'));
        $reduced = json_decode($this->formatter->format($empty, new FormatterContext())->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('only architecture rules were selected', $reduced['metricsNotCollectedReason']);
        self::assertSame($data['abstentions'], $reduced['abstentions']);
        self::assertSame($data['violationsMeta'], $reduced['violationsMeta']);
    }

    #[Test]
    public function itKeepsOrderedFindingsAndDebtWhenMetricSectionsAreUnavailable(): void
    {
        self::assertFalse($this->formatter->needsMetrics());
        $findings = [];
        foreach (['Z', 'A'] as $name) {
            $findings[] = self::finding(new Location(RelativePath::fromString("src/{$name}.php"), 1), SymbolPath::forClass('Shop', $name), 'architecture.coverage-gap', 'architecture.coverage-gap', 'Missing layer', Severity::Warning);
        }
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: $findings,
            filesAnalyzed: 2,
            filesSkipped: 0,
            duration: 0,
            coverage: new ReportCoverage(2, 2, 0, 0),
            health: new ReportHealth(techDebtMinutes: 30, metricsNotCollectedReason: 'only architecture rules were selected'),
        );
        $context = new FormatterContext(groupBy: GroupBy::NamespaceName);
        $data = json_decode($this->formatter->format($report, $context)->body, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('only architecture rules were selected', $data['metricsNotCollectedReason']);
        self::assertArrayHasKey('metrics', $data);
        self::assertNull($data['metrics']);
        self::assertNull($data['health']);
        self::assertNull($data['summary']['debtPer1kLoc']);
        foreach (['inheritanceDepthOutcomes', 'computedMetricOutcomes', 'worstNamespaces', 'worstClasses', 'topIssues', 'abstentions'] as $key) {
            self::assertSame([], $data[$key]);
        }
        self::assertSame(30, $data['summary']['techDebtMinutes']);
        self::assertSame(2, $data['summary']['warningCount']);
        self::assertSame(2, $data['coverage']['analyzed']);
        self::assertSame(2, $data['violationsMeta']['shown']);
        self::assertFalse($data['violationsMeta']['truncated']);
        self::assertSame(['src/A.php', 'src/Z.php'], array_column($data['violations'], 'file'));
        self::assertSame($data['violations'], $data['violationGroups']['Shop']['violations']);
    }

    #[Test]
    public function itKeepsBothViewsOfOneEdgeInViolationsAndRanking(): void
    {
        $file = RelativePath::fromString('src/Shop.php');
        $source = SymbolPath::forClass('App', 'Shop');
        $subject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(
            $source,
            $file,
            \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0),
        ));
        $findings = [];
        $ranked = [];
        foreach (['roles', 'subjects'] as $view) {
            $finding = new Finding(
                new Location($file, 7),
                $subject,
                $source,
                'architecture.layer-violation',
                'architecture.layer-violation',
                \sprintf('View "%s": Forbidden dependency', $view),
                Severity::Warning,
                dependencyTarget: SymbolPath::forClass('App', 'Orders'),
                dependencyType: \Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType::New_,
                occurrenceKey: \Qualimetrix\Analysis\Finding\Contract\OccurrenceKey::semantic('test-edge', ['view' => $view]),
            );
            $findings[] = $finding;
            $ranked[] = new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($finding, 10, null, 5, 3);
        }
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: $findings,
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
            health: new ReportHealth(topIssues: $ranked),
        );
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['roles', 'subjects'], array_column($data['topIssues'], 'view'));
        self::assertSame($data['violations'][0]['edge'], $data['violations'][1]['edge']);
        self::assertCount(2, array_unique(array_column($data['violations'], 'occurrence')));
        $byOccurrence = array_column($data['violations'], 'view', 'occurrence');
        foreach ($data['topIssues'] as $issue) {
            self::assertSame($issue['view'], $byOccurrence[$issue['occurrence']]);
        }
    }

    #[Test]
    public function itMarksPreciseSitesAfterIndependentViolationAndRankingLimits(): void
    {
        $file = RelativePath::fromString('src/Edges.php');
        $symbol = SymbolPath::forClass('App', 'Edges');
        $findings = [];
        $ranked = [];
        foreach ([9, 10, 11] as $line) {
            $finding = self::finding(new Location($file, $line, precise: true), $symbol, 'complexity.ccn', 'complexity.ccn', 'Repeated', Severity::Warning);
            $findings[] = $finding;
            $ranked[] = new RankedIssue($finding, 20 - $line, null, 5, 3);
        }
        $builder = ReportBuilder::create()->addFindings($findings);
        $health = new ReportHealth(topIssues: $ranked);
        $report = $builder->build(changedSites: new ChangedSites(['src/Edges.php' => [[10, 11]]]))->withHealth($health);
        foreach ([[1, 2], [2, 1]] as [$limit, $top]) {
            $context = new FormatterContext(groupBy: GroupBy::File, detailLimit: $limit, topIssuesLimit: $top);
            $data = json_decode($this->formatter->format($report, $context)->body, true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($data['violations'], $data['violationGroups']['src/Edges.php']['violations']);
            self::assertSame(3, $data['violationsMeta']['total']);
            foreach (['violations' => $limit, 'topIssues' => $top] as $section => $count) {
                self::assertSame(range(9, 8 + $count), array_column($data[$section], 'line'));
                self::assertArrayNotHasKey('changed', $data[$section][0]);
                if ($count === 2) {
                    self::assertTrue($data[$section][1]['changed']);
                }
            }
            $plain = $this->formatter->format($builder->build()->withHealth($health), $context)->body;
            self::assertStringNotContainsString('"changed"', $plain);
        }
    }

    #[Test]
    public function itRepairsThePublishedRecordInBothFlatAndGroupedOutput(): void
    {
        $file = RelativePath::fromString('src/Copy.php');
        $finding = self::finding(new Location($file, 7), SymbolPath::forFile($file), 'duplication.clone', 'duplication.clone', "Copy\xFF", Severity::Warning);
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
        );
        $context = new FormatterContext(groupBy: GroupBy::File);
        $data = json_decode($this->formatter->format($report, $context)->body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(2, $data['invalidUtf8Replaced']);
        self::assertSame('Copy%FF', $data['violations'][0]['message']);
        self::assertSame($data['violations'], $data['violationGroups']['src/Copy.php']['violations']);
        self::assertArrayNotHasKey('report', $data['violations'][0]);
    }

    #[Test]
    public function itCapsBySeverityThenImpactBeforePublishingInIdentityOrder(): void
    {
        $info = self::finding(Location::none(), SymbolPath::forNamespace('A'), 'code-smell.goto', 'code-smell.goto', 'Info', Severity::Info);
        $low = self::finding(new Location(RelativePath::fromString('src/A.php'), 1), SymbolPath::forClass('Shop', 'A'), 'complexity.ccn', 'complexity.ccn', 'Low error', Severity::Error);
        $high = self::finding(new Location(RelativePath::fromString('src/Z.php'), 1), SymbolPath::forClass('Shop', 'Z'), 'complexity.ccn', 'complexity.ccn', 'High error', Severity::Error);
        $ranked = [new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($high, 50, null, 5, 3), new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($low, 10, null, 5, 3)];
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$info, $low, $high],
            filesAnalyzed: 2,
            filesSkipped: 0,
            duration: 0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(topIssues: $ranked),
        );
        $data = json_decode($this->formatter->format($report, new FormatterContext(options: ['violations' => '1']))->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(['High error'], array_column($data['violations'], 'message'));
        self::assertSame(3, $data['violationsMeta']['total']);
    }

    #[Test]
    public function itCapsUnrankedFindingsBySeverityAndPlace(): void
    {
        $info = self::finding(Location::none(), SymbolPath::forNamespace('A'), 'code-smell.goto', 'code-smell.goto', 'Info', Severity::Info);
        $error = self::finding(new Location(RelativePath::fromString('src/Z.php'), 1), SymbolPath::forClass('Shop', 'Z'), 'complexity.ccn', 'complexity.ccn', 'Error', Severity::Error);
        $data = json_decode($this->formatter->format(new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$info, $error],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
        ), new FormatterContext(options: ['violations' => '1']))->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(['Error'], array_column($data['violations'], 'message'));
    }

    #[Test]
    public function itCarriesTheFindingRecordAndAcceptedLevelIntoTopIssues(): void
    {
        $finding = self::finding(Location::none(), SymbolPath::forNamespace('Shop'), 'computed', 'health.cohesion', 'Low cohesion', Severity::Warning, 20, recommendation: 'Split the namespace.', threshold: 30)->reportedAsBreach(new \Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel([25], 1));
        $issue = new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($finding, 10, null, 5, 3);
        $data = json_decode($this->formatter->format(new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(topIssues: [$issue]),
        ), new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('acceptedLevel', $data['topIssues'][0]);
        foreach ($data['violations'][0] as $key => $value) {
            self::assertSame($value, $data['topIssues'][0][$key]);
        }
    }

    #[Test]
    public function itKeepsLiteralPercentAndMalformedByteFileGroupsDistinct(): void
    {
        $findings = [];
        foreach (['src/%FF.php', "src/\xFF.php"] as $path) {
            $file = RelativePath::fromString($path);
            $findings[] = self::finding(
                new Location($file, 1),
                SymbolPath::forFile($file),
                'duplication.clone',
                'duplication.clone',
                'Physical copy',
                Severity::Warning,
            );
        }
        $report = ReportBuilder::create()->addFindings($findings)->filesAnalyzed(2)->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext(groupBy: GroupBy::File))->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(2, $data['violationGroups']);
        self::assertSame(['src/%25FF.php', 'src/%FF.php'], array_keys($data['violationGroups']));
        self::assertSame([1, 1], array_column(array_values($data['violationGroups']), 'count'));
        $groupSubjects = [];
        foreach ($data['violationGroups'] as $group) {
            foreach ($group['violations'] as $finding) {
                $groupSubjects[] = $finding['subject'];
            }
        }
        $subjects = array_column($data['violations'], 'subject');
        sort($subjects);
        sort($groupSubjects);
        self::assertSame($subjects, $groupSubjects);
        self::assertCount(2, array_unique($groupSubjects));
    }

    #[Test]
    public function itReturnsJsonName(): void
    {
        self::assertSame('json', $this->formatter->getName());
    }

    #[Test]
    public function itReturnsDefaultGroupByNone(): void
    {
        self::assertSame(GroupBy::None, $this->formatter->getDefaultGroupBy());
    }

    #[Test]
    public function itReturnsValidJson(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(10)
            ->filesSkipped(0)
            ->duration(0.5)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;

        self::assertJson($output);
    }

    #[Test]
    public function itFormatsEmptyReport(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(42)
            ->filesSkipped(0)
            ->duration(0.15)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Meta section
        self::assertArrayHasKey('version', $data['meta']);
        self::assertIsString($data['meta']['version']);
        self::assertSame('qmx', $data['meta']['package']);
        self::assertArrayHasKey('timestamp', $data['meta']);
        self::assertIsArray($data['meta']);
        self::assertSame(['version', 'package', 'timestamp', 'docs', 'llmsTxt'], array_keys($data['meta']));
        self::assertSame(ProductIdentity::docsUrl(), $data['meta']['docs']);
        self::assertSame(ProductIdentity::llmsTxtUrl(), $data['meta']['llmsTxt']);

        // Summary
        self::assertSame(42, $data['summary']['filesAnalyzed']);
        self::assertSame(0, $data['summary']['filesSkipped']);
        self::assertSame(0.15, $data['summary']['duration']);
        self::assertSame(0, $data['summary']['violationCount']);
        self::assertSame(0, $data['summary']['errorCount']);
        self::assertSame(0, $data['summary']['warningCount']);
        self::assertSame(0, $data['summary']['techDebtMinutes']);

        // Empty sections
        self::assertNull($data['health']);
        self::assertSame([], $data['worstNamespaces']);
        self::assertSame([], $data['worstClasses']);
        self::assertSame([], $data['violations']);
    }

    /**
     * The section is always present, so the document's shape does not depend
     * on whether the configuration drew a warning.
     */
    #[Test]
    public function itPublishesTheConfigurationDiagnosticsSectionEvenWhenEmpty(): void
    {
        $empty = json_decode($this->formatter->format(ReportBuilder::create()->build(), new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('configurationDiagnostics', $empty);
        self::assertSame([], $empty['configurationDiagnostics']);

        $diagnostic = [
            'message' => '"only_rules" is written empty in configuration file "qmx.yaml" and replaces the list preset "focused" wrote.',
            'source' => [
                ['kind' => 'preset', 'name' => 'focused', 'imported_by' => null],
                ['kind' => 'file', 'name' => 'qmx.yaml', 'imported_by' => null],
            ],
        ];
        $report = ReportBuilder::create()->configurationDiagnostics([$diagnostic])->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([$diagnostic], $data['configurationDiagnostics']);
    }

    #[Test]
    public function itProducesIso8601Timestamp(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 0,
            filesSkipped: 0,
            duration: 0.0,
        );
        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        $timestamp = $data['meta']['timestamp'];
        $parsed = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $timestamp);
        self::assertInstanceOf(DateTimeImmutable::class, $parsed);
    }

    #[Test]
    public function itFormatsReportWithFindings(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Service/UserService.php'), 42),
                symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'calculateDiscount'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Cyclomatic complexity of 25 exceeds threshold of 10',
                severity: Severity::Error,
                metricValue: 25,
                threshold: 10,
                recommendation: 'Cyclomatic complexity: 25 (threshold: 10) — too many code paths',
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Service/UserService.php'), 120),
                symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'processOrder'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Cyclomatic complexity of 12 exceeds threshold of 10',
                severity: Severity::Warning,
                metricValue: 12,
                threshold: 10,
                recommendation: 'Cyclomatic complexity: 12 (threshold: 10) — too many code paths',
            ))
            ->filesAnalyzed(42)
            ->filesSkipped(1)
            ->duration(0.23)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Findings are flat list, sorted by severity (error first)
        self::assertCount(2, $data['violations']);

        $v1 = $data['violations'][0];
        self::assertSame('src/Service/UserService.php', $v1['file']);
        self::assertSame(42, $v1['line']);
        self::assertSame('App\Service\UserService::calculateDiscount', $v1['symbol']);
        self::assertSame('App\Service', $v1['namespace']);
        self::assertSame('complexity.ccn', $v1['rule']);
        self::assertSame('complexity.ccn', $v1['code']);
        self::assertSame('error', $v1['severity']);
        self::assertSame('Cyclomatic complexity of 25 exceeds threshold of 10', $v1['message']);
        self::assertSame(25, $v1['metricValue']);
        self::assertSame(10, $v1['threshold']);

        $v2 = $data['violations'][1];
        self::assertSame(120, $v2['line']);
        self::assertSame('warning', $v2['severity']);

        // Summary
        self::assertSame(42, $data['summary']['filesAnalyzed']);
        self::assertSame(1, $data['summary']['filesSkipped']);
        self::assertSame(2, $data['summary']['violationCount']);
        self::assertSame(1, $data['summary']['errorCount']);
        self::assertSame(1, $data['summary']['warningCount']);
    }

    #[Test]
    public function itUsesDisplayMessageFallbackForFinding(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Foo.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'Foo'),
                ruleName: 'test',
                code: 'test',
                message: 'Technical message only',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.01)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // message field always uses the raw finding message
        self::assertSame('Technical message only', $data['violations'][0]['message']);
    }

    /**
     * One key, one field, within the document: `message` is the finding's
     * message in both sections, and the recommendation has a key of its own.
     */
    #[Test]
    public function itGivesMessageOneMeaningAcrossTheViolationsAndTopIssuesSections(): void
    {
        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Foo.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Foo'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Cyclomatic complexity is 79, exceeds threshold of 20.',
            severity: Severity::Error,
            recommendation: 'Cyclomatic complexity: 79 (threshold: 20) - too many code paths',
        );
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.1,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(topIssues: [new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($finding, 10.0, null, 30, 3)]),
        );

        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame($data['violations'][0]['message'], $data['topIssues'][0]['message']);
        self::assertSame('Cyclomatic complexity is 79, exceeds threshold of 20.', $data['topIssues'][0]['message']);
        self::assertSame($finding->recommendation, $data['topIssues'][0]['recommendation']);
    }

    #[Test]
    public function itIncludesHealthScores(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 100,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'complexity' => new HealthScore(
                    name: 'complexity',
                    score: 65.0,
                    label: 'Fair',
                    warningThreshold: 50.0,
                    errorThreshold: 25.0,
                    coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
                    decomposition: [
                        new DecompositionItem(
                            metricKey: 'complexity.ccn.avg',
                            humanName: 'Cyclomatic (avg)',
                            value: 8.2,
                            goodValue: 'below 4',
                            direction: 'lower_is_better',
                            explanation: 'too many code paths per method',
                        ),
                    ],
                ),
                'cohesion' => new HealthScore(
                    name: 'cohesion',
                    score: 45.0,
                    label: 'Poor',
                    warningThreshold: 50.0,
                    errorThreshold: 25.0,
                    coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
                ),
            ], [], [])),
        );

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertNotNull($data['health']);
        self::assertArrayHasKey('complexity', $data['health']);
        self::assertArrayHasKey('cohesion', $data['health']);

        $complexity = $data['health']['complexity'];
        self::assertEquals(65.0, $complexity['score']);
        self::assertSame('Fair', $complexity['label']);
        self::assertEquals(50.0, $complexity['threshold']['warning']);
        self::assertEquals(25.0, $complexity['threshold']['error']);

        // Decomposition always included in JSON
        self::assertCount(1, $complexity['decomposition']);
        $d = $complexity['decomposition'][0];
        self::assertSame('complexity.ccn.avg', $d['metric']);
        self::assertSame('Cyclomatic (avg)', $d['humanName']);
        self::assertSame(8.2, $d['value']);
        self::assertSame('below 4', $d['good']);
        self::assertSame('lower_is_better', $d['direction']);

        // Cohesion has empty decomposition
        self::assertSame([], $data['health']['cohesion']['decomposition']);
    }

    #[Test]
    public function itShowsHealthInScopedReporting(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 8,
            filesSkipped: 0,
            duration: 0.4,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'complexity' => new HealthScore('complexity', 65.0, 'Fair', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        $context = new FormatterContext(run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Health is always shown now — full graph is always available
        self::assertNotNull($data['health']);
        self::assertArrayHasKey('complexity', $data['health']);
    }

    #[Test]
    public function itIncludesWorstNamespaces(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 100,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Payment')),
                    healthOverall: 31.0,
                    label: 'Critical',
                    reason: 'low cohesion, high complexity',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 12,
                        classCount: 4,
                        metrics: ['coupling.cbo.avg' => 8.5],
                        healthScores: ['complexity' => 28.0, 'cohesion' => 25.0],
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ], [])),
        );

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(1, $data['worstNamespaces']);
        $ns = $data['worstNamespaces'][0];
        self::assertSame('App\Payment', $ns['symbolPath']);
        self::assertEquals(31.0, $ns['healthOverall']);
        self::assertSame('Critical', $ns['label']);
        self::assertSame('low cohesion, high complexity', $ns['reason']);
        self::assertSame(12, $ns['violationCount']);
        self::assertSame(4, $ns['size.class-count.sum']);
        self::assertArrayNotHasKey('size.class-count', $ns);
        self::assertArrayNotHasKey('file', $ns);
        self::assertArrayNotHasKey('metrics', $ns);
        self::assertEquals(['complexity' => 28.0, 'cohesion' => 25.0], $ns['healthScores']);
    }

    #[Test]
    public function itIncludesWorstClasses(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 100,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [], [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(SymbolPath::forClass('App\Payment', 'PaymentService'), RelativePath::fromString('src/Payment/PaymentService.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
                    healthOverall: 28.0,
                    label: 'Critical',
                    reason: '32 methods, high coupling',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 5,
                        classCount: 0,
                        metrics: ['size.method-count' => 32, 'coupling.cbo' => 18],
                        healthScores: ['complexity' => 12.0, 'cohesion' => 8.0],
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ])),
        );

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(1, $data['worstClasses']);
        $cls = $data['worstClasses'][0];
        self::assertSame('App\Payment\PaymentService', $cls['symbolPath']);
        self::assertSame('src/Payment/PaymentService.php', $cls['file']);
        self::assertEquals(28.0, $cls['healthOverall']);
        self::assertSame('Critical', $cls['label']);
        self::assertSame(5, $cls['violationCount']);
        self::assertArrayNotHasKey('size.class-count', $cls);
        self::assertSame(['size.method-count' => 32, 'coupling.cbo' => 18], $cls['metrics']);
        self::assertEquals(['complexity' => 12.0, 'cohesion' => 8.0], $cls['healthScores']);
    }

    #[Test]
    public function itIncludesAllFindingsByDefault(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 55; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(55, $data['violations']);
        // Summary shows total count
        self::assertSame(55, $data['summary']['violationCount']);
    }

    #[Test]
    public function itShowsAllFindingsWhenDetailEnabled(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 55; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $context = new FormatterContext(detailLimit: 0);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(55, $data['violations']);
    }

    #[Test]
    public function itOverridesDetailWithFormatOptViolations(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 20; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();

        // --detail + --format-opt violations=5 → explicit opt wins
        $context = new FormatterContext(detailLimit: 0, options: ['violations' => '5']);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(5, $data['violations']);
    }

    #[Test]
    public function itShowsNoViolationsWhenFormatOptViolationsIsZero(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: 'Test',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(options: ['violations' => '0']);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([], $data['violations']);
        self::assertSame(1, $data['summary']['violationCount']);
    }

    #[Test]
    public function itShowsAllViolationsWhenFormatOptViolationsIsAll(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 55; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $context = new FormatterContext(options: ['violations' => 'all']);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(55, $data['violations']);
    }

    #[Test]
    public function itFiltersFindingsByNamespace(): void
    {
        // Findings are pre-filtered by CheckFindingProjection before reaching the formatter.
        // Only in-scope findings are passed to the report builder, beside the
        // count of what the selection left out.
        $report = ReportBuilder::create()
            ->outOfScope(new OutOfScopeFindings(0, 0, 0))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Payment/Pay.php'), 10),
                symbolPath: SymbolPath::forClass('App\Payment', 'PayService'),
                ruleName: 'test',
                code: 'test',
                message: 'In Payment',
                severity: Severity::Error,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Payment/Gateway/Stripe.php'), 20),
                symbolPath: SymbolPath::forClass('App\Payment\Gateway', 'Stripe'),
                ruleName: 'test',
                code: 'test',
                message: 'In Payment Gateway',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(3)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Payment'));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Only Payment findings (boundary-aware: App\Payment and App\Payment\Gateway)
        self::assertCount(2, $data['violations']);
        self::assertSame('In Payment Gateway', $data['violations'][0]['message']);
        self::assertSame('In Payment', $data['violations'][1]['message']);

        // Summary reflects filtered set
        self::assertSame(2, $data['summary']['violationCount']);
        self::assertSame(1, $data['summary']['errorCount']);
        self::assertSame(1, $data['summary']['warningCount']);
        // filesAnalyzed stays global
        self::assertSame(3, $data['summary']['filesAnalyzed']);
        // techDebtMinutes recalculated for filtered findings (2 × 15min default)
        self::assertSame(30, $data['summary']['techDebtMinutes']);
    }

    /**
     * The section keeps its shape under a drill-down: the numerator of
     * `debtPer1kLoc` would be the selection's and its denominator the
     * project's, so the key says "not applicable" by value.
     *
     * "Under a drill-down" is the report's own `outOfScope`, the one fact
     * that also decides the `outOfScope` key — not the context's selector,
     * which a second copy of the predicate would read and could disagree on.
     */
    #[Test]
    public function itKeepsTheSummaryShapeUnderADrillDown(): void
    {
        $plain = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 3,
            filesSkipped: 0,
            duration: 0.1,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(debtPer1kLoc: 5.4),
        );
        $selected = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 3,
            filesSkipped: 0,
            duration: 0.1,
            selection: new ReportSelection(outOfScope: new OutOfScopeFindings(1, 0, 0)),
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(debtPer1kLoc: 5.4),
        );

        $plainData = json_decode($this->formatter->format($plain, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);
        $scopedData = json_decode($this->formatter->format($selected, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(array_keys($plainData['summary']), array_keys($scopedData['summary']));
        self::assertSame(5.4, $plainData['summary']['debtPer1kLoc']);
        self::assertNull($plainData['outOfScope']);
        self::assertNull($scopedData['summary']['debtPer1kLoc']);
        self::assertSame(1, $scopedData['outOfScope']['errorCount']);
    }

    #[Test]
    public function itSelectsSeverityBeforeTheIdentityPrintOrder(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'produced first, ordered last',
                severity: Severity::Error,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 1),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'cohesion.lcom',
                code: 'cohesion.lcom',
                message: 'produced last, ordered first',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $data = json_decode(
            $this->formatter->format($report, new FormatterContext(options: ['violations' => '1']))->body,
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        self::assertCount(1, $data['violations']);
        self::assertSame('produced first, ordered last', $data['violations'][0]['message']);
        self::assertTrue($data['violationsMeta']['truncated']);
    }

    #[Test]
    public function itFiltersFindingsByNamespaceBoundaryAware(): void
    {
        // App\PaymentGateway is NOT in App\Payment scope — CheckFindingProjection
        // would filter it out before reaching the formatter. Empty report.
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Payment'));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([], $data['violations']);
    }

    #[Test]
    public function itFiltersFindingsByClass(): void
    {
        // Only the matching class finding is passed (pre-filtered by CheckFindingProjection)
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Payment/Pay.php'), 10),
                symbolPath: SymbolPath::forMethod('App\Payment', 'PayService', 'process'),
                ruleName: 'test',
                code: 'test',
                message: 'In PayService',
                severity: Severity::Error,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(class: 'App\Payment\PayService');
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(1, $data['violations']);
        self::assertSame('In PayService', $data['violations'][0]['message']);

        // Summary reflects filtered set
        self::assertSame(1, $data['summary']['violationCount']);
    }

    #[Test]
    public function itProducesNullForNanAndInfMetricValues(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'maintainability.mi',
                code: 'maintainability.mi',
                message: 'MI is NaN',
                severity: Severity::Warning,
                metricValue: \NAN,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 20),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'maintainability.mi',
                code: 'maintainability.mi',
                message: 'MI is INF',
                severity: Severity::Warning,
                metricValue: \INF,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;

        // Should produce valid JSON (NaN/INF would break json_encode)
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertNull($data['violations'][0]['metricValue']);
        self::assertNull($data['violations'][1]['metricValue']);
    }

    #[Test]
    public function itSortsFindingsByCanonicalIdentity(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test.a',
                message: 'Warning low exceedance',
                severity: Severity::Warning,
                metricValue: 11,
                threshold: 10,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 20),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'test',
                code: 'test.b',
                message: 'Error low exceedance',
                severity: Severity::Error,
                metricValue: 11,
                threshold: 10,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/C.php'), 30),
                symbolPath: SymbolPath::forClass('App', 'C'),
                ruleName: 'test',
                code: 'test.c',
                message: 'Warning high exceedance',
                severity: Severity::Warning,
                metricValue: 50,
                threshold: 10,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/D.php'), 40),
                symbolPath: SymbolPath::forClass('App', 'D'),
                ruleName: 'test',
                code: 'test.d',
                message: 'Error high exceedance',
                severity: Severity::Error,
                metricValue: 50,
                threshold: 10,
            ))
            ->filesAnalyzed(4)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame('test.a', $data['violations'][0]['code']);
        self::assertSame('test.b', $data['violations'][1]['code']);
        self::assertSame('test.c', $data['violations'][2]['code']);
        self::assertSame('test.d', $data['violations'][3]['code']);
    }

    #[Test]
    public function itRendersInfoSeverityWithoutUsingItAsTheSortKey(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'architecture.coverage-gap',
                code: 'architecture.coverage-gap',
                message: 'Class not assigned to a layer',
                severity: Severity::Info,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 1),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Complexity 12',
                severity: Severity::Warning,
                metricValue: 12,
                threshold: 10,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/C.php'), 1),
                symbolPath: SymbolPath::forClass('App', 'C'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Complexity 25',
                severity: Severity::Error,
                metricValue: 25,
                threshold: 20,
            ))
            ->filesAnalyzed(3)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // JSON severity uses the enum value ('info', 'warning', 'error')
        $severities = array_map(static fn(array $v): string => $v['severity'], $data['violations']);
        self::assertSame(['info', 'warning', 'error'], $severities);

        // Find the info finding and verify its rendered string
        $infoFinding = null;
        foreach ($data['violations'] as $finding) {
            if ($finding['severity'] === 'info') {
                $infoFinding = $finding;
                break;
            }
        }
        self::assertNotNull($infoFinding);
        self::assertSame('info', $infoFinding['severity']);
    }

    #[Test]
    public function itSortsNullThresholdFindingsByIdentity(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 20),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'code-smell',
                code: 'code-smell.eval',
                message: 'No threshold',
                severity: Severity::Warning,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: 'Has threshold',
                severity: Severity::Warning,
                metricValue: 20,
                threshold: 10,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame('code-smell.eval', $data['violations'][0]['code']);
        self::assertSame('test', $data['violations'][1]['code']);
    }

    #[Test]
    public function itFormatsNamespaceLevelFinding(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Service/UserService.php')),
                symbolPath: SymbolPath::forNamespace('App\Service'),
                ruleName: 'size.namespace',
                code: 'size.namespace',
                message: 'Namespace too large',
                severity: Severity::Error,
                metricValue: 16,
            ))
            ->filesAnalyzed(10)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        $v = $data['violations'][0];
        self::assertNull($v['line']);
        self::assertSame('App\Service', $v['symbol']);
        self::assertSame('App\Service', $v['namespace']);
    }

    #[Test]
    public function itFormatsFilelessFinding(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: Location::none(),
                symbolPath: SymbolPath::forNamespace('App'),
                ruleName: 'architecture.circular',
                code: 'architecture.circular',
                message: 'Circular dependency detected',
                severity: Severity::Error,
            ))
            ->filesAnalyzed(10)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        $v = $data['violations'][0];
        self::assertNull($v['file']);
        self::assertNull($v['line']);
    }

    #[Test]
    public function itLimitsWorstNamespacesWithTopNOption(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 100,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\A')), 20.0, 'Critical', 'bad', new WorstOffenderEvidence(5, 3), [50.0, 30.0]),
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\B')), 25.0, 'Critical', 'bad', new WorstOffenderEvidence(3, 2), [50.0, 30.0]),
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\C')), 30.0, 'Critical', 'bad', new WorstOffenderEvidence(2, 1), [50.0, 30.0]),
            ], [])),
        );

        $context = new FormatterContext(options: ['top' => '2']);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(2, $data['worstNamespaces']);
    }

    #[Test]
    public function itSanitizesNanInHealthScores(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.1,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'test' => new HealthScore(
                    name: 'test',
                    score: \NAN,
                    label: 'Unknown',
                    warningThreshold: 50.0,
                    errorThreshold: 25.0,
                    coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
                    decomposition: [
                        new DecompositionItem('metric', 'Test', \INF, 'below 10', 'lower_is_better', 'bad'),
                    ],
                ),
            ], [], [])),
        );

        // Should not throw — NaN/INF are sanitized to null
        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertNull($data['health']['test']['score']);
        self::assertNull($data['health']['test']['decomposition'][0]['value']);
    }

    #[Test]
    public function itProducesNullForEmptyHealthScores(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 0.5,
        );

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertNull($data['health']);
    }

    #[Test]
    public function itFiltersWorstOffendersByNamespace(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 100,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Payment')), 30.0, 'Critical', 'bad', new WorstOffenderEvidence(5, 3), [50.0, 30.0]),
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Payment\Gateway')), 25.0, 'Critical', 'bad', new WorstOffenderEvidence(3, 2), [50.0, 30.0]),
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\User')), 35.0, 'Critical', 'bad', new WorstOffenderEvidence(2, 1), [50.0, 30.0]),
            ], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Payment'));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(2, $data['worstNamespaces']);
        self::assertSame('App\Payment\Gateway', $data['worstNamespaces'][0]['symbolPath']);
        self::assertSame('App\Payment', $data['worstNamespaces'][1]['symbolPath']);
    }

    #[Test]
    public function itRejectsAnInvalidViolationsOptionThatBypassedTheCommandLine(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 55; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $context = new FormatterContext(options: ['violations' => 'invalid']);

        // The command line refuses this value before any formatter runs; one
        // that bypassed that door is a wiring defect, not "no limit".
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('--format-opt violations=invalid reached a formatter unparsed');

        $this->formatter->format($report, $context)->body;
    }

    #[Test]
    public function itShowsOffendersInScopedReporting(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 8,
            filesSkipped: 0,
            duration: 0.4,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App')), 30.0, 'Critical', 'bad', new WorstOffenderEvidence(5, 3), [50.0, 30.0]),
            ], [
                new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(SymbolPath::forClass('App', 'Foo'), RelativePath::fromString('src/Foo.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))), 20.0, 'Critical', 'bad', new WorstOffenderEvidence(1, 0), [50.0, 30.0]),
            ])),
        );

        $context = new FormatterContext(run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Scoped reporting: offenders and health are always shown (full graph available)
        self::assertNotEmpty($data['worstNamespaces']);
        self::assertNotEmpty($data['worstClasses']);
    }

    #[Test]
    public function itSortsNanMetricValueByIdentity(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test.a',
                message: 'NaN metric',
                severity: Severity::Warning,
                metricValue: \NAN,
                threshold: 10,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 20),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'test',
                code: 'test.b',
                message: 'Normal metric',
                severity: Severity::Warning,
                metricValue: 25,
                threshold: 10,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(2, $data['violations']);
        self::assertSame('test.a', $data['violations'][0]['code']);
        self::assertSame('test.b', $data['violations'][1]['code']);
    }

    #[Test]
    public function itShowsNamespaceHealthScoresWithNamespaceFilter(): void
    {
        $nsPath = SymbolPath::forNamespace('App\Service');
        $nsMetrics = \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag::fromArray([
            'health.overall' => 40.0,
            'health.complexity' => 55.0,
            'health.cohesion' => 25.0,
            'size.class-count' => 5,
        ]);

        $metrics = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $metrics->method('has')->willReturnCallback(
            static fn(SymbolPath $sp): bool => $sp->toCanonical() === $nsPath->toCanonical(),
        );
        $metrics->method('get')->willReturnCallback(
            static fn(SymbolPath $sp): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag => $sp->toCanonical() === $nsPath->toCanonical()
                ? $nsMetrics
                : new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag(),
        );
        $metrics->method('all')->willReturnCallback(
            static fn(\Qualimetrix\Core\Symbol\SymbolLevel $level): array => $level === \Qualimetrix\Core\Symbol\SymbolLevel::Namespace_
                ? [new \Qualimetrix\Core\Symbol\SymbolInfo($nsPath, \Qualimetrix\Core\Path\RelativePath::fromString('src/Service'), 0)]
                : [],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 50,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 72.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Should use namespace-level scores, not project-level
        self::assertNotNull($data['health']);
        self::assertArrayHasKey('overall', $data['health']);
        self::assertEquals(40.0, $data['health']['overall']['score']);
        self::assertArrayHasKey('complexity', $data['health']);
        self::assertEquals(55.0, $data['health']['complexity']['score']);
        self::assertArrayHasKey('cohesion', $data['health']);
        self::assertEquals(25.0, $data['health']['cohesion']['score']);
    }

    #[Test]
    public function itSelectsReportWorstClassesWithoutRebuildingFromMetrics(): void
    {
        $classPath = SymbolPath::forClass('App\Service', 'UserService');
        $classMetrics = \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag::fromArray([
            'health.overall' => 25.0,
            'health.complexity' => 20.0,
            'health.cohesion' => 15.0,
            'size.method-count' => 32,
            'coupling.cbo' => 18,
        ]);

        $nsPath = SymbolPath::forNamespace('App\Service');
        $nsMetrics = \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag::fromArray([
            'health.overall' => 40.0,
        ]);

        $metrics = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $metrics->method('has')->willReturnCallback(
            static fn(SymbolPath $sp): bool => $sp->toCanonical() === $nsPath->toCanonical(),
        );
        $metrics->method('get')->willReturnCallback(
            static fn(SymbolPath $sp): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag => match ($sp->toCanonical()) {
                $nsPath->toCanonical() => $nsMetrics,
                $classPath->toCanonical() => $classMetrics,
                default => new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag(),
            },
        );
        $subject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($classPath, \Qualimetrix\Core\Path\RelativePath::fromString('src/Service/UserService.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)));
        $metrics->method('allClassDeclarations')->willReturn([new \Qualimetrix\Core\Symbol\SymbolInfo($subject, \Qualimetrix\Core\Path\RelativePath::fromString('src/Service/UserService.php'), 1)]);
        $metrics->method('getSubject')->willReturn($classMetrics);

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 50,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 72.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [new WorstOffender(
                $subject,
                42.0,
                'Poor',
                'carried reason',
                new WorstOffenderEvidence(2, 0, ['size.method-count' => 32], ['complexity' => 20.0, 'cohesion' => 15.0]),
                [50.0, 30.0],
            )])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // The report snapshot wins over the repository value (25).
        self::assertCount(1, $data['worstClasses']);
        self::assertSame('App\Service\UserService', $data['worstClasses'][0]['symbolPath']);
        self::assertEquals(42.0, $data['worstClasses'][0]['healthOverall']);
        self::assertSame('carried reason', $data['worstClasses'][0]['reason']);
        self::assertSame('src/Service/UserService.php', $data['worstClasses'][0]['file']);
        self::assertSame(32, $data['worstClasses'][0]['metrics']['size.method-count']);
    }

    #[Test]
    public function itReturnsNullHealthWhenNoNsMetricsWithNamespaceFilter(): void
    {
        $metrics = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $metrics->method('has')->willReturn(false);
        $metrics->method('get')->willReturn(new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag());
        $metrics->method('all')->willReturn([]);

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 50,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 72.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\NonExistent'));
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Returns null when namespace has no health data (no misleading fallback)
        self::assertNull($data['health']);
    }

    #[Test]
    public function itIncludesShownCountInFindingsMeta(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 55; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(55, $data['violationsMeta']['total']);
        self::assertSame(55, $data['violationsMeta']['shown']);
        self::assertNull($data['violationsMeta']['limit']);
        self::assertFalse($data['violationsMeta']['truncated']);
    }

    #[Test]
    public function itShowsShownEqualsTotalInFindingsMeta(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 10; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $output = $this->formatter->format($report, new FormatterContext())->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(10, $data['violationsMeta']['total']);
        self::assertSame(10, $data['violationsMeta']['shown']);
        self::assertFalse($data['violationsMeta']['truncated']);
    }

    #[Test]
    public function itOverridesDefaultWithFormatOptLimit(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 20; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $context = new FormatterContext(options: ['limit' => '5']);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(5, $data['violations']);
        self::assertSame(20, $data['violationsMeta']['total']);
        self::assertSame(5, $data['violationsMeta']['shown']);
        self::assertTrue($data['violationsMeta']['truncated']);
    }

    #[Test]
    public function itShowsAllFindingsWhenFormatOptLimitIsZero(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        for ($i = 0; $i < 55; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation {$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $context = new FormatterContext(options: ['limit' => '0']);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(55, $data['violations']);
        self::assertSame(55, $data['violationsMeta']['total']);
        self::assertSame(55, $data['violationsMeta']['shown']);
        self::assertNull($data['violationsMeta']['limit']);
        self::assertFalse($data['violationsMeta']['truncated']);
    }

    /**
     * `violations` and `limit` set one value, and the command line refuses
     * the pair; a formatter that still receives both is wired wrong, and
     * picking one would drop the other in silence.
     */
    #[Test]
    public function itRefusesToPickBetweenViolationsAndLimit(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('violations and limit reached the formatter together');

        $this->formatter->format($report, new FormatterContext(options: ['violations' => '3', 'limit' => '10']))->body;
    }

    #[Test]
    public function itDoesNotIncludeFindingGroupsWhenGroupByNone(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: 'Test',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(groupBy: GroupBy::None);
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('violationGroups', $data);
        self::assertArrayHasKey('violations', $data);
    }

    #[Test]
    public function itIncludesFindingGroupsWhenGroupByClassName(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Service/UserService.php'), 42),
                symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'calculate'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Too complex',
                severity: Severity::Error,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Service/UserService.php'), 120),
                symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'process'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Also complex',
                severity: Severity::Warning,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Model/Order.php'), 15),
                symbolPath: SymbolPath::forClass('App\Model', 'Order'),
                ruleName: 'size.class-count',
                code: 'size.class-count',
                message: 'Too large',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(
            groupBy: GroupBy::ClassName,
            isGroupByExplicit: true,
            options: ['violations' => 'all'],
        );
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        // Flat findings are always present
        self::assertArrayHasKey('violations', $data);
        self::assertCount(3, $data['violations']);

        // Grouped findings are present
        self::assertArrayHasKey('violationGroups', $data);
        self::assertArrayHasKey('App\Service\UserService', $data['violationGroups']);
        self::assertArrayHasKey('App\Model\Order', $data['violationGroups']);

        $userServiceGroup = $data['violationGroups']['App\Service\UserService'];
        self::assertSame(2, $userServiceGroup['count']);
        self::assertCount(2, $userServiceGroup['violations']);

        $orderGroup = $data['violationGroups']['App\Model\Order'];
        self::assertSame(1, $orderGroup['count']);
        self::assertCount(1, $orderGroup['violations']);
    }

    #[Test]
    public function itIncludesFindingGroupsWhenGroupByNamespaceName(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Service/UserService.php'), 42),
                symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'calculate'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Too complex',
                severity: Severity::Error,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Model/Order.php'), 15),
                symbolPath: SymbolPath::forClass('App\Model', 'Order'),
                ruleName: 'size.class-count',
                code: 'size.class-count',
                message: 'Too large',
                severity: Severity::Warning,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/Model/Product.php'), 20),
                symbolPath: SymbolPath::forClass('App\Model', 'Product'),
                ruleName: 'size.class-count',
                code: 'size.class-count',
                message: 'Also large',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(3)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(
            groupBy: GroupBy::NamespaceName,
            isGroupByExplicit: true,
            options: ['violations' => 'all'],
        );
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('violationGroups', $data);
        self::assertArrayHasKey('App\Service', $data['violationGroups']);
        self::assertArrayHasKey('App\Model', $data['violationGroups']);

        // App\Model has 2 findings — sorted first (worst first)
        $findingGroups = $data['violationGroups'];
        \assert(\is_array($findingGroups));
        $keys = array_keys($findingGroups);
        self::assertSame('App\Model', $keys[0]);
        self::assertSame('App\Service', $keys[1]);

        self::assertSame(2, $data['violationGroups']['App\Model']['count']);
        self::assertSame(1, $data['violationGroups']['App\Service']['count']);
    }

    #[Test]
    public function itIncludesFindingGroupsWhenGroupByFile(): void
    {
        $report = ReportBuilder::create()
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: 'Test A',
                severity: Severity::Warning,
            ))
            ->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), 20),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'test',
                code: 'test',
                message: 'Test B',
                severity: Severity::Warning,
            ))
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(
            groupBy: GroupBy::File,
            isGroupByExplicit: true,
            options: ['violations' => 'all'],
        );
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('violationGroups', $data);
        self::assertCount(2, $data['violationGroups']);
    }

    #[Test]
    public function itBuildsFindingGroupsFromTruncatedList(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        // Add 5 findings to ClassA, 3 to ClassB
        for ($i = 0; $i < 5; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/A.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'A'),
                ruleName: 'test',
                code: 'test',
                message: "Violation A{$i}",
                severity: Severity::Warning,
            ));
        }

        for ($i = 0; $i < 3; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'test',
                code: 'test',
                message: "Violation B{$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();

        // Limit to 4 findings — groups should be built from the truncated list
        $context = new FormatterContext(
            groupBy: GroupBy::ClassName,
            isGroupByExplicit: true,
            options: ['violations' => '4'],
        );
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertCount(4, $data['violations']);
        self::assertSame(8, $data['violationsMeta']['total']);
        self::assertTrue($data['violationsMeta']['truncated']);

        // Groups are built from the 4 shown findings
        $totalGrouped = 0;
        foreach ($data['violationGroups'] as $group) {
            $totalGrouped += $group['count'];
        }
        self::assertSame(4, $totalGrouped);
    }

    #[Test]
    public function itReturnsEmptyFindingGroupsWhenNoFindings(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $context = new FormatterContext(
            groupBy: GroupBy::ClassName,
            isGroupByExplicit: true,
        );
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('violationGroups', $data);
        self::assertSame([], $data['violationGroups']);
    }

    #[Test]
    public function itSortsFindingGroupsByCountDescending(): void
    {
        $builder = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1);

        // 1 finding for ClassA
        $builder->addFinding(self::finding(
            location: new Location(RelativePath::fromString('src/A.php'), 1),
            symbolPath: SymbolPath::forClass('App', 'A'),
            ruleName: 'test',
            code: 'test',
            message: 'Test',
            severity: Severity::Warning,
        ));

        // 3 findings for ClassB
        for ($i = 0; $i < 3; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/B.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'B'),
                ruleName: 'test',
                code: 'test',
                message: "Test B{$i}",
                severity: Severity::Warning,
            ));
        }

        // 2 findings for ClassC
        for ($i = 0; $i < 2; $i++) {
            $builder->addFinding(self::finding(
                location: new Location(RelativePath::fromString('src/C.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'C'),
                ruleName: 'test',
                code: 'test',
                message: "Test C{$i}",
                severity: Severity::Warning,
            ));
        }

        $report = $builder->build();
        $context = new FormatterContext(
            groupBy: GroupBy::ClassName,
            isGroupByExplicit: true,
            options: ['violations' => 'all'],
        );
        $output = $this->formatter->format($report, $context)->body;
        $data = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        $keys = array_keys($data['violationGroups']);
        // ClassB (3) first, then ClassC (2), then ClassA (1)
        self::assertSame('App\B', $keys[0]);
        self::assertSame('App\C', $keys[1]);
        self::assertSame('App\A', $keys[2]);
    }

    /**
     * Builds a finding fixture with an explicit declaration or aggregate
     * subject, preserving the production contract without hiding it behind a
     * legacy fallback.
     *
     * @param list<\Qualimetrix\Analysis\Finding\Contract\Location> $relatedLocations
     */
    private static function finding(
        \Qualimetrix\Analysis\Finding\Contract\Location $location,
        \Qualimetrix\Core\Symbol\SymbolPath $symbolPath,
        string $ruleName,
        string $code,
        string $message,
        \Qualimetrix\Analysis\Finding\Contract\Severity $severity,
        int|float|null $metricValue = null,
        array $relatedLocations = [],
        string|CycleExplanationInterface|null $recommendation = null,
        int|float|null $threshold = null,
        ?\Qualimetrix\Core\Symbol\SymbolPath $dependencyTarget = null,
        ?\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType $dependencyType = null,
        ?\Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel $acceptedLevel = null,
        ?\Qualimetrix\Analysis\Finding\Contract\OccurrenceKey $occurrenceKey = null,
        ?\Qualimetrix\Core\Symbol\MetricSubject $subject = null,
    ): Finding {
        $subject ??= match ($symbolPath->getType()) {
            \Qualimetrix\Core\Symbol\SymbolType::File,
            \Qualimetrix\Core\Symbol\SymbolType::Namespace_,
            \Qualimetrix\Core\Symbol\SymbolType::Project => \Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbolPath),
            default => \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($symbolPath, $location->file ?? \Qualimetrix\Core\Path\RelativePath::fromString('tests/Reporting/fixture.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
        };

        return new Finding(
            location: $location,
            subject: $subject,
            symbolPath: $symbolPath,
            ruleName: $ruleName,
            code: $code,
            message: $message,
            severity: $severity,
            metricValue: $metricValue,
            relatedLocations: $relatedLocations,
            recommendation: $recommendation,
            threshold: $threshold,
            dependencyTarget: $dependencyTarget,
            dependencyType: $dependencyType,
            acceptedLevel: $acceptedLevel,
            occurrenceKey: $occurrenceKey,
        );
    }

    #[Test]
    public function itPublishesAStableEmptyAndNonfailureComputedOutcomeField(): void
    {
        $empty = json_decode($this->formatter->format(ReportBuilder::create()->build(), new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], $empty['computedMetricOutcomes']);
        $report = ReportBuilder::create()->computedMetricEvaluation(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary([
            new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricValueAbsence(
                'computed.custom',
                \Qualimetrix\Core\Symbol\SymbolLevel::Project,
                2,
                1,
                ['missing.input'],
                [\Qualimetrix\Core\Symbol\MetricSubject::aggregate(\Qualimetrix\Core\Symbol\SymbolPath::forProject())],
            ),
        ]))->build();
        $data = json_decode($this->formatter->format($report, new FormatterContext())->body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([[
            'metric' => 'computed.custom', 'level' => 'project', 'missingKeysCount' => 2,
            'noValueCount' => 1, 'missingKeys' => ['missing.input'], 'subjects' => ['project:'],
        ]], $data['computedMetricOutcomes']);
        self::assertSame(0, $data['summary']['errorCount']);
    }

}
