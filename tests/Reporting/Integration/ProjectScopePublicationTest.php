<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Integration;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterRegistryInterface;
use Qualimetrix\Reporting\Contract\Report\ReportProjectScope;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\FindingProjection\SuppressionComposition;
use Qualimetrix\Reporting\Formatter\Prose\GlyphMode;
use Qualimetrix\Reporting\Formatter\Prose\ProseText;
use Qualimetrix\Reporting\ReportBuilder;

/**
 * A run over a slice of the project silences the channels that judge only a
 * whole-project run; a run over a project without a readable manifest judges
 * them against the paths alone. Either is a fact about the report the stderr
 * warning does not carry past `-q` or a machine format, so every format with a
 * place for it publishes the state.
 */
#[CoversClass(ReportProjectScope::class)]
final class ProjectScopePublicationTest extends TestCase
{
    private const array CHANNELS = ['architecture.unreachable-layer', 'discovery.unmatched-exclude'];

    private const array UNKNOWN_CHANNELS = ['suppression.unmatched-namespace'];

    private const array UNKNOWN_VALUES = [['channel' => 'suppression.unmatched-namespace', 'option' => 'suppress_namespaces', 'pattern' => 'subtree:Tests']];

    private const array NAMESPACE_VALUE = ['channel' => 'suppression.unmatched-namespace', 'option' => 'suppress_namespaces', 'pattern' => 'exact:App\\Removed'];

    private const array SKIPPED_VALUES = [['channel' => 'suppression.unmatched-path', 'option' => 'suppress_paths', 'pattern' => 'subtree:tests/Legacy']];

    /** @return iterable<string, array{string}> */
    public static function documentFormats(): iterable
    {
        foreach (['json', 'metrics', 'suppressed'] as $format) {
            yield $format => [$format];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function noticeFormats(): iterable
    {
        foreach (['sarif', 'github', 'html', 'text', 'summary', 'health'] as $format) {
            yield $format => [$format];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function formatsWithoutAPlace(): iterable
    {
        foreach (['gitlab', 'checkstyle'] as $format) {
            yield $format => [$format];
        }
    }

    /** The key is there in every state, with the same keys inside it. */
    #[Test]
    #[DataProvider('documentFormats')]
    public function itPreservesSourceReasonsWhenPublishingSkippedValues(string $format): void
    {
        $reason = new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason(\Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReasonKind::NoDeclaredCode, ['source' => '/fixture/composer.json']);
        $scope = ReportProjectScope::unknown()->withReasons([$reason])->withUnjudgedValues([
            ['channel' => 'suppression.unmatched-path', 'option' => 'suppress_paths', 'pattern' => 'subtree:tests/Legacy'],
        ]);
        $published = self::decode($this->format($format, $scope))['projectScope'];
        self::assertSame([$reason->toArray()], $published['reasons']);
        self::assertSame(self::SKIPPED_VALUES, $published['unjudgedValues']);
    }

    #[Test]
    #[DataProvider('documentFormats')]
    public function itPublishesTheStateUnderOneKeyOfOneShape(string $format): void
    {
        $narrowed = self::decode($this->format($format, self::narrowed()))['projectScope'];

        self::assertSame(
            ['state' => 'narrowed', 'uncoveredAutoloadTargets' => ['lib/'], 'unjudgedChannels' => self::CHANNELS, 'unjudgedValues' => [], 'reasons' => []],
            $narrowed,
        );
        self::assertSame(
            ['state' => 'covered', 'uncoveredAutoloadTargets' => [], 'unjudgedChannels' => [], 'unjudgedValues' => [], 'reasons' => []],
            self::decode($this->format($format, ReportProjectScope::covered()))['projectScope'],
        );
        self::assertSame(
            [
                'state' => 'covered',
                'uncoveredAutoloadTargets' => [],
                'unjudgedChannels' => ['suppression.unmatched-path'],
                'unjudgedValues' => self::SKIPPED_VALUES,
                'reasons' => [],
            ],
            self::decode($this->format($format, self::coveredWithSkippedValues()))['projectScope'],
        );
        self::assertSame(
            [
                'state' => 'unknown',
                'uncoveredAutoloadTargets' => [],
                'unjudgedChannels' => self::UNKNOWN_CHANNELS,
                'unjudgedValues' => self::UNKNOWN_VALUES,
                'reasons' => [],
            ],
            self::decode($this->format($format, self::unknown()))['projectScope'],
        );
    }

    #[Test]
    #[DataProvider('noticeFormats')]
    public function itNamesANarrowedRunAndTheChannelsItDidNotJudge(string $format): void
    {
        $output = $this->format($format, self::narrowed());

        self::assertStringContainsString('Project scope narrowed', $output);
        self::assertStringContainsString('lib/', $output);
        self::assertStringContainsString('architecture.unreachable-layer, discovery.unmatched-exclude', $output);
    }

    #[Test]
    public function itKeepsMalformedSourceReasonDataInThePublishedDescription(): void
    {
        $reason = new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason(
            \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReasonKind::OmittedComposerRoot,
            ['candidate' => "src/K\xFF/composer.json", 'cause' => 'unreadable manifest'],
        );
        $description = ReportProjectScope::covered()->withReasons([$reason])->describe();

        self::assertNotNull($description);
        self::assertStringContainsString('omitted-composer-root', $description);
        self::assertStringContainsString("K\xFF/composer.json", $description);
        $published = ProseText::publish($description, GlyphMode::Unicode);
        self::assertStringContainsString('K%FF/composer.json', $published->body);
        self::assertSame(1, $published->escapedStrings);
        self::assertStringContainsString('unreadable manifest', $description);

        $notifications = self::decode($this->format('sarif', ReportProjectScope::covered()->withReasons([$reason])))['runs'][0]['invocations'][0]['toolExecutionNotifications'];
        self::assertStringContainsString('K%FF/composer.json', $notifications[0]['message']['text']);
        self::assertSame('QMX-PUBLICATION-INVALID-UTF8', $notifications[1]['descriptor']['id']);
    }

    #[Test]
    public function itKeepsValidSourceReasonJsonUnchanged(): void
    {
        $reason = new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason(
            \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReasonKind::OmittedComposerRoot,
            ['candidate' => 'src/K%FF/composer.json', 'cause' => 'unreadable manifest'],
        );

        self::assertSame(
            'Project scope covered. Source reasons: ' . json_encode($reason->toArray(), \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . '.',
            ReportProjectScope::covered()->withReasons([$reason])->describe(),
        );
    }

    #[Test]
    public function itKeepsMalformedSourceReasonInTheHtmlBannerAndCountsItsRepair(): void
    {
        $reason = new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason(
            \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReasonKind::OmittedComposerRoot,
            ['candidate' => "src/K\xFF/composer.json", 'cause' => 'unreadable manifest'],
        );
        $symbol = \Qualimetrix\Core\Symbol\SymbolPath::forProject();
        $finding = new \Qualimetrix\Analysis\Finding\Contract\Finding(
            \Qualimetrix\Analysis\Finding\Contract\Location::none(),
            \Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbol),
            $symbol,
            'duplication.clone',
            'duplication.clone',
            "Source K\xFF",
            \Qualimetrix\Analysis\Finding\Contract\Severity::Warning,
        );
        $report = ReportBuilder::create()
            ->addFinding($finding)
            ->metrics(new InMemoryMetricRepository())
            ->filesAnalyzed(2)
            ->projectScope(ReportProjectScope::covered()->withReasons([$reason]))
            ->build();
        $registry = (new ContainerFactory())->create()->get(FormatterRegistryInterface::class);
        self::assertInstanceOf(FormatterRegistryInterface::class, $registry);
        $formatted = $registry->get('html')->format($report, new FormatterContext(useColor: false));
        $document = \Dom\HTMLDocument::createFromString($formatted->body, \LIBXML_NOERROR);
        $banner = (new \Dom\XPath($document))->evaluate('string(//*[@data-qmx-project-scope])');

        self::assertIsString($banner);
        self::assertStringContainsString('K%FF/composer.json', $banner);
        self::assertGreaterThan(0, $formatted->escapedStrings);
        $payloadText = (new \Dom\XPath($document))->evaluate('string(//*[@id="report-data"])');
        self::assertIsString($payloadText);
        $payload = self::decode($payloadText);
        self::assertSame($formatted->escapedStrings, $payload['invalidUtf8Replaced']);
    }

    /** The list formats publish under a name of their own, not under a coverage failure's. */
    #[Test]
    public function itPublishesUnderTheProjectScopeName(): void
    {
        $sentence = (string) self::unknown()->describe();

        self::assertSame(
            '::notice title=run.project-scope::' . $sentence . "\n",
            $this->format('github', self::unknown()),
        );
        self::assertSame(
            [['level' => 'note', 'message' => ['text' => $sentence], 'descriptor' => ['id' => 'QMX-RUN-PROJECT-SCOPE']]],
            self::decode($this->format('sarif', self::unknown()))['runs'][0]['invocations'][0]['toolExecutionNotifications'],
        );
        self::assertStringContainsString('data-qmx-project-scope="unknown"', $this->format('html', self::unknown()));
    }

    #[Test]
    #[DataProvider('noticeFormats')]
    public function itNamesARunWhosePathsWereTakenAsTheProject(string $format): void
    {
        $output = $this->format($format, self::unknown());

        self::assertStringContainsString('Project scope unknown', $output);
        self::assertStringContainsString('suppress_namespaces', $output);
        self::assertStringContainsString('subtree:Tests', $output);
    }

    /**
     * A covered run that skipped a value is not the ordinary one: without the
     * line it read exactly like a run that judged the value and found it bound.
     */
    #[Test]
    #[DataProvider('noticeFormats')]
    public function itNamesTheValuesACoveredRunSkipped(string $format): void
    {
        $output = $this->format($format, self::coveredWithSkippedValues());

        self::assertStringContainsString('Project scope covered', $output);
        self::assertStringContainsString('suppress_paths', $output);
        self::assertStringContainsString('subtree:tests/Legacy', $output);
    }

    #[Test]
    #[DataProvider('noticeFormats')]
    public function itBoundsTheSkippedValuesNamedInNotices(string $format): void
    {
        $output = $this->format($format, ReportProjectScope::covered()->withUnjudgedValues(self::twentySkippedValues()));
        if ($format === 'html') {
            $document = \Dom\HTMLDocument::createFromString($output, \LIBXML_NOERROR);
            $banner = (new \Dom\XPath($document))->evaluate('string(//*[@data-qmx-project-scope])');
            self::assertIsString($banner);
            $output = $banner;
        } elseif ($format === 'sarif') {
            $output = self::decode($output)['runs'][0]['invocations'][0]['toolExecutionNotifications'][0]['message']['text'];
        }

        foreach (['01', '02', '03'] as $index) {
            self::assertStringContainsString('suppression.unmatched-path suppress_paths "subtree:tests/Case' . $index . '"', $output);
        }
        self::assertStringContainsString('and 17 more; the json, metrics and suppressed formats list every value', $output);
        self::assertStringNotContainsString('subtree:tests/Case04', $output);
        self::assertStringNotContainsString('subtree:tests/Case20', $output);

        $firstThree = 'Project scope covered: the analysed paths cover every autoload target.'
            . ' Channels with no judged value: suppression.unmatched-path. Values not judged:'
            . ' suppression.unmatched-path suppress_paths "subtree:tests/Case01",'
            . ' suppression.unmatched-path suppress_paths "subtree:tests/Case02",'
            . ' suppression.unmatched-path suppress_paths "subtree:tests/Case03"';
        self::assertSame(
            $firstThree . '.',
            ReportProjectScope::covered()->withUnjudgedValues(\array_slice(self::twentySkippedValues(), 0, 3))->describe(),
        );
        self::assertSame(
            $firstThree . ', and 1 more; the json, metrics and suppressed formats list every value.',
            ReportProjectScope::covered()->withUnjudgedValues(\array_slice(self::twentySkippedValues(), 0, 4))->describe(),
        );
    }

    #[Test]
    public function itRepairsAnInvalidScopePathOnceInTheHtmlBanner(): void
    {
        $scope = ReportProjectScope::covered()->withUnjudgedValues([
            ['channel' => 'architecture.stale-root-exception', 'option' => 'required_root_exceptions', 'pattern' => "src/\xFF\u{202E}\n.php"],
        ]);
        $html = $this->format('html', $scope);
        self::assertStringContainsString('src/%FF%E2%80%AE%0A.php', $html);
        self::assertStringContainsString('1 published string(s) contained invalid UTF-8', $html);
    }

    #[Test]
    public function itKeepsEverySkippedValueInJson(): void
    {
        $values = self::twentySkippedValues();
        $scope = ReportProjectScope::covered()->withUnjudgedValues($values);

        self::assertSame($values, self::decode($this->format('json', $scope))['projectScope']['unjudgedValues']);
    }

    #[Test]
    public function itNamesUnjudgedChannelsOfACoveredRun(): void
    {
        $scope = ReportProjectScope::measured(
            new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement(
                new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(
                    \Qualimetrix\Core\Path\AbsolutePath::fromString('/fixture'),
                    true,
                    [],
                    [],
                    [],
                    true,
                    [],
                    (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read(\Qualimetrix\Core\Path\AbsolutePath::fromString('/fixture')),
                ),
                [],
                \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState::Covered,
                [],
                new \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement([
                    \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor::Generated,
                ]),
            ),
            [],
            [],
        );

        self::assertContains('architecture.unreachable-layer', $scope->unjudgedChannels);
        self::assertStringContainsString('architecture.unreachable-layer', (string) $scope->describe());
    }

    #[Test]
    public function itOmitsTheNamespaceChannelWhenARemovedFileLeftOneOfItsValuesJudged(): void
    {
        $scope = self::coveredByRemovedCode([self::NAMESPACE_VALUE], ['suppression.unmatched-namespace']);

        self::assertNotContains('suppression.unmatched-namespace', $scope->unjudgedChannels);
        self::assertContains('architecture.unreachable-layer', $scope->unjudgedChannels);
        self::assertSame(
            $scope->unjudgedChannels,
            self::decode($this->format('json', $scope))['projectScope']['unjudgedChannels'],
        );
    }

    #[Test]
    public function itNamesTheNamespaceChannelWhenNoValueOfItWasJudged(): void
    {
        $scope = self::coveredByRemovedCode([self::NAMESPACE_VALUE], []);

        self::assertContains('suppression.unmatched-namespace', $scope->unjudgedChannels);
        self::assertSame([self::NAMESPACE_VALUE], self::decode($this->format('json', $scope))['projectScope']['unjudgedValues']);
    }

    /** A caller that computes no values, as the directive audit does, has no evidence of a judged one. */
    #[Test]
    public function itStillNamesTheNamespaceChannelWhenTheCallerComputedNoValues(): void
    {
        self::assertContains('suppression.unmatched-namespace', self::coveredByRemovedCode([], [])->unjudgedChannels);
    }

    /**
     * @param list<array{channel: string, option: string, pattern: string}> $values
     * @param list<string> $judgedChannels
     */
    private static function coveredByRemovedCode(array $values, array $judgedChannels): ReportProjectScope
    {
        return ReportProjectScope::measured(
            new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement(
                new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(
                    \Qualimetrix\Core\Path\AbsolutePath::fromString('/fixture'),
                    true,
                    [],
                    [],
                    [],
                    true,
                    [],
                    (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read(\Qualimetrix\Core\Path\AbsolutePath::fromString('/fixture')),
                ),
                [],
                \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState::Covered,
                [],
                new \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement([
                    \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor::Exclude,
                ]),
            ),
            $values,
            $judgedChannels,
        );
    }

    /** A narrowed run judges no value, so it has none to skip, and a list beside its channels could only contradict them. */
    #[Test]
    public function itRefusesSkippedValuesOnANarrowedRun(): void
    {
        $this->expectException(LogicException::class);

        self::narrowed()->withUnjudgedValues([]);
    }

    /** A covered run is the ordinary one and adds no entry to a list or a line to prose. */
    #[Test]
    #[DataProvider('noticeFormats')]
    public function itAddsNothingForACoveredRun(string $format): void
    {
        self::assertStringNotContainsString('Project scope', $this->format($format, ReportProjectScope::covered()));
    }

    /**
     * Every entry of these formats is a finding to its consumer, and narrowing
     * the run is the caller's choice, not a defect to count.
     */
    #[Test]
    #[DataProvider('formatsWithoutAPlace')]
    public function itPublishesNothingOfTheStateInAFormatWithoutAPlace(string $format): void
    {
        $covered = $this->format($format, ReportProjectScope::covered());

        self::assertSame($covered, $this->format($format, self::narrowed()));
        self::assertSame($covered, $this->format($format, self::unknown()));
        self::assertSame($covered, $this->format($format, self::coveredWithSkippedValues()));
    }

    private static function unknown(): ReportProjectScope
    {
        return ReportProjectScope::unknown()->withUnjudgedValues([
            self::UNKNOWN_VALUES[0],
        ]);
    }

    private static function coveredWithSkippedValues(): ReportProjectScope
    {
        return ReportProjectScope::covered()->withUnjudgedValues([
            self::SKIPPED_VALUES[0],
        ]);
    }

    /** @return list<array{channel: string, option: string, pattern: string}> */
    private static function twentySkippedValues(): array
    {
        return array_map(
            static fn(int $index): array => [
                'channel' => 'suppression.unmatched-path',
                'option' => 'suppress_paths',
                'pattern' => \sprintf('subtree:tests/Case%02d', $index),
            ],
            range(1, 20),
        );
    }

    private static function narrowed(): ReportProjectScope
    {
        return ReportProjectScope::narrowed(['lib/'], self::CHANNELS);
    }

    private function format(string $format, ReportProjectScope $projectScope): string
    {
        $report = ReportBuilder::create()
            ->metrics(new InMemoryMetricRepository())
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->coverage(new ReportCoverage(2, 2, 0, 0))
            ->projectScope($projectScope)
            // Read only by `suppressed`, which refuses a report without it.
            ->suppressionComposition(new SuppressionComposition([]))
            ->build();

        /** @var FormatterRegistryInterface $registry */
        $registry = (new ContainerFactory())->create()->get(FormatterRegistryInterface::class);

        return $registry->get($format)->format($report, new FormatterContext(useColor: false, basePath: '/project'))->body;
    }

    /** @return array<mixed> */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
