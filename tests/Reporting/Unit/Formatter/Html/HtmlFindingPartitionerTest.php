<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Html;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Formatter\Html\HtmlFindingPartitioner;
use Qualimetrix\Reporting\Formatter\Html\HtmlTreeNode;

#[CoversClass(HtmlFindingPartitioner::class)]
final class HtmlFindingPartitionerTest extends TestCase
{
    private HtmlFindingPartitioner $partitioner;

    protected function setUp(): void
    {
        $this->partitioner = new HtmlFindingPartitioner(new \Qualimetrix\Reporting\FindingPublication\FindingRecord(new \Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry(\Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry::alwaysHigherMagnitude(), \Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes::withRealValues()), new \Qualimetrix\Reporting\Formatter\Json\JsonSanitizer()));
    }

    // --- partition() tests ---

    #[Test]
    public function itPlacesGlobalNamespaceAndFunctionFindingsOnTheGlobalNode(): void
    {
        $root = new HtmlTreeNode('Project', HtmlFindingPartitioner::ROOT, 'project');
        $global = new HtmlTreeNode('(no namespace)', '(no namespace)', 'namespace');
        $namespace = self::finding(Location::none(), SymbolPath::forNamespace(''), 'size.class-count', 'size.class-count', 'Global count', Severity::Warning);
        $function = self::finding(Location::none(), SymbolPath::forGlobalFunction('', 'work'), 'complexity.ccn', 'complexity.ccn', 'Global function', Severity::Warning);
        $result = $this->partitioner->partition([$namespace, $function], ['' => $root, '(no namespace)' => $global], FileNamespaceIndex::fromRepository(null));

        self::assertSame(['(no namespace)' => [$namespace, $function]], $result);
    }

    #[Test]
    public function itPublishesTheSameFindingRecordAsJson(): void
    {
        $node = new HtmlTreeNode('Shop', 'Shop', 'namespace');
        $finding = self::finding(Location::none(), SymbolPath::forNamespace('Shop'), 'computed', 'health.cohesion', 'Low cohesion', Severity::Warning, 20, recommendation: 'Split the namespace.', threshold: 30);
        $finding = $finding->reportedAsBreach(new \Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel([25], 1));
        $this->partitioner->attach(['Shop' => $node], ['Shop' => [$finding]], new FormatterContext(), FileNamespaceIndex::fromRepository(null));
        $registry = new \Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry(\Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry::alwaysHigherMagnitude(), \Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes::withRealValues());
        $json = new \Qualimetrix\Reporting\Formatter\Json\JsonFindingSection(new \Qualimetrix\Reporting\FindingPublication\FindingRecord($registry, new \Qualimetrix\Reporting\Formatter\Json\JsonSanitizer()));
        $expected = $json->format([$finding], new FormatterContext(), FileNamespaceIndex::fromRepository(null))[0];

        self::assertSame($expected, $node->findings[0]);
    }

    #[Test]
    public function itPreservesBaselineStatusInTheHtmlPayload(): void
    {
        $node = new HtmlTreeNode('(project)', '(project)', 'project');
        $base = self::finding(location: Location::none(), symbolPath: SymbolPath::forProject(), ruleName: 'computed', code: 'health.overall', message: 'low health', severity: Severity::Warning, metricValue: 20);
        $accepted = new \Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel([30], 1);
        $this->partitioner->attach(['(project)' => $node], ['(project)' => [$base, $base->reportedAsBreach($accepted), $base->reportedUncompared($accepted, 'exclusions-differ')]], new FormatterContext(), FileNamespaceIndex::fromRepository(null));
        self::assertNull($node->findings[0]['acceptedLevel']);
        self::assertNull($node->findings[0]['baselineVerdict']);
        self::assertNull($node->findings[0]['baselineReason']);
        self::assertSame('breached', $node->findings[1]['baselineVerdict']);
        self::assertNull($node->findings[1]['baselineReason']);
        self::assertSame('error', $node->findings[1]['severity']);
        self::assertSame($node->findings[1]['acceptedLevel'], $node->findings[2]['acceptedLevel']);
        self::assertSame('not-compared', $node->findings[2]['baselineVerdict']);
        self::assertSame('exclusions-differ', $node->findings[2]['baselineReason']);
        self::assertSame('warning', $node->findings[2]['severity']);
    }

    #[Test]
    public function itPartitionsEmptyFindingsList(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');

        $result = $this->partitioner->partition([], ['App\\Service' => $node], FileNamespaceIndex::fromRepository(null));

        self::assertSame([], $result);
    }

    #[Test]
    public function itAttachesClassFindingToClassNode(): void
    {
        $id = MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App', 'Service'), RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0)))->toCanonical();
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class', $id);

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        $result = $this->partitioner->partition([$finding], [$id => $node], FileNamespaceIndex::fromRepository(null));

        self::assertCount(1, $result);
        self::assertArrayHasKey($id, $result);
        self::assertSame([$finding], $result[$id]);
    }

    #[Test]
    public function itAttachesMethodFindingToParentClassNode(): void
    {
        $classId = MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App', 'Service'), RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0)))->toCanonical();
        $classNode = new HtmlTreeNode('Service', 'App\\Service', 'class', $classId);

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 25),
            symbolPath: SymbolPath::forMethod('App', 'Service', 'calculate'),
            ruleName: 'complexity.cognitive',
            code: 'complexity.cognitive',
            message: 'Too cognitive',
            severity: Severity::Warning,
        );

        $owner = DeclarationPath::of(SymbolPath::forClass('App', 'Service'), RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0));
        $metrics = new InMemoryMetricRepository();
        $metrics->addCallable(new CallableWithMetrics(
            DeclarationPath::of($finding->symbolPath, RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0)),
            0,
            CallableKind::Method,
            null,
            $owner,
            $owner,
            new MetricBag(),
        ));
        $result = $this->partitioner->partition([$finding], [$classId => $classNode], FileNamespaceIndex::fromRepository(null), $metrics);

        self::assertCount(1, $result);
        self::assertArrayHasKey($classId, $result);
        self::assertSame([$finding], $result[$classId]);
    }

    #[Test]
    public function itPartitionsNamespaceFinding(): void
    {
        $nsNode = new HtmlTreeNode('App\\Service', 'App\\Service', 'namespace');

        $finding = self::finding(
            location: Location::none(),
            symbolPath: SymbolPath::forNamespace('App\\Service'),
            ruleName: 'size.namespace-size',
            code: 'size.namespace-size',
            message: 'Too many classes',
            severity: Severity::Warning,
        );

        $result = $this->partitioner->partition([$finding], ['App\\Service' => $nsNode], FileNamespaceIndex::fromRepository(null));

        self::assertCount(1, $result);
        self::assertArrayHasKey('App\\Service', $result);
    }

    #[Test]
    public function itPutsAFileFindingWithoutASoleClassOnTheRoot(): void
    {
        $classNode = new HtmlTreeNode('Service', 'App\\Service', 'class');
        $root = new HtmlTreeNode('<project>', HtmlFindingPartitioner::ROOT, 'project');

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/helpers.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('src/helpers.php')),
            ruleName: 'size.loc',
            code: 'size.loc',
            message: 'File too large',
            severity: Severity::Warning,
        );

        $result = $this->partitioner->partition([$finding], ['App\\Service' => $classNode, '' => $root], FileNamespaceIndex::fromRepository(null));

        self::assertSame(['' => [$finding]], $result);
        $subject = MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App', 'Service'), RelativePath::fromString('src/helpers.php'), DeclarationOrdinal::fromRank(0)))->toCanonical();
        $soleClass = $this->soleClassIn('src/helpers.php', 'App', 'Service');
        $exactNode = new HtmlTreeNode('Service', 'App\\Service', 'class', $subject);
        self::assertSame(
            [$subject => [$finding]],
            $this->partitioner->partition([$finding], [$subject => $exactNode, '' => $root], FileNamespaceIndex::fromRepository($soleClass), $soleClass),
            'a file declaring one class shows its file findings on that class',
        );
        $helpers = RelativePath::fromString('src/helpers.php');
        $soleClass->add(SymbolPath::forFile($helpers), (new MetricBag())->withEntry(FileNamespaceIndex::LEXICAL_NAMESPACE_ENTRY, ['namespace' => 'App\\B']), $helpers, 1);
        self::assertSame(
            ['' => [$finding]],
            $this->partitioner->partition([$finding], [$subject => $exactNode, '' => $root], FileNamespaceIndex::fromRepository($soleClass), $soleClass),
            'a file that also opens another namespace is not narrowed to its one class',
        );
    }

    /**
     * A file finding in a class-free file lands where its record says it
     * belongs: on the one namespace the file opens, as JSON groups it. A file
     * opening two namespaces lands on their common ancestor, and a namespace
     * with no node of its own on its nearest ancestor that has one.
     */
    #[Test]
    public function itPutsAFileFindingOfAClassFreeFileOnTheNamespaceItsRecordNames(): void
    {
        $root = new HtmlTreeNode('<project>', HtmlFindingPartitioner::ROOT, 'project');
        $app = new HtmlTreeNode('App', 'App', 'namespace');
        $svc = new HtmlTreeNode('Svc', 'App\\Svc', 'namespace');
        $global = new HtmlTreeNode('(no namespace)', '(no namespace)', 'namespace');
        $nodes = ['' => $root, 'App' => $app, 'App\\Svc' => $svc, '(no namespace)' => $global];
        $index = self::lexicalNamespaces([
            'src/script.php' => ['App\\Svc'],
            'src/two.php' => ['App\\Svc', 'App\\Other'],
            'src/deep.php' => ['App\\Svc\\Deep'],
            'src/apart.php' => ['App\\Svc', 'Lib'],
            'src/mixed.php' => ['App\\Svc', ''],
        ]);
        $findings = [];
        foreach (['script', 'two', 'deep', 'apart', 'mixed', 'bare'] as $name) {
            $file = RelativePath::fromString("src/{$name}.php");
            $findings[$name] = self::finding(new Location($file, 4), SymbolPath::forFile($file), 'code-smell.eval', 'code-smell.eval', 'eval', Severity::Error);
        }

        self::assertSame(
            ['App\\Svc' => [$findings['script'], $findings['deep']], 'App' => [$findings['two']], '' => [$findings['apart'], $findings['mixed']], '(no namespace)' => [$findings['bare']]],
            $this->partitioner->partition(array_values($findings), $nodes, $index),
        );
    }

    /** @param array<string, list<string>> $namespacesByFile */
    private static function lexicalNamespaces(array $namespacesByFile): FileNamespaceIndex
    {
        $repository = new InMemoryMetricRepository();
        foreach ($namespacesByFile as $path => $namespaces) {
            $bag = new MetricBag();
            foreach ($namespaces as $namespace) {
                $bag = $bag->withEntry(FileNamespaceIndex::LEXICAL_NAMESPACE_ENTRY, ['namespace' => $namespace]);
            }
            $file = RelativePath::fromString($path);
            $repository->add(SymbolPath::forFile($file), $bag, $file, 1);
        }

        return FileNamespaceIndex::fromRepository($repository);
    }

    #[Test]
    public function itFallsBackToNamespaceNodeForMethodWhenClassNodeMissing(): void
    {
        $nsNode = new HtmlTreeNode('App', 'App', 'namespace');

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forMethod('App', 'Service', 'calculate'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        // No class node exists, only the namespace node
        $result = $this->partitioner->partition([$finding], ['App' => $nsNode], FileNamespaceIndex::fromRepository(null));

        self::assertCount(1, $result);
        self::assertArrayHasKey('App', $result);
        self::assertSame([$finding], $result['App']);
    }

    #[Test]
    public function itFallsBackToNamespaceNodeForClassWhenClassNodeMissing(): void
    {
        $nsNode = new HtmlTreeNode('App', 'App', 'namespace');

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        $result = $this->partitioner->partition([$finding], ['App' => $nsNode], FileNamespaceIndex::fromRepository(null));

        self::assertCount(1, $result);
        self::assertArrayHasKey('App', $result);
    }

    private function soleClassIn(string $file, string $namespace, string $class): InMemoryMetricRepository
    {
        $metrics = new InMemoryMetricRepository();
        $logical = SymbolPath::forClass($namespace, $class);
        $metrics->addSubject(
            MetricSubject::declaration(DeclarationPath::of($logical, RelativePath::fromString($file), DeclarationOrdinal::fromRank(0))),
            MetricBag::fromArray([]),
            RelativePath::fromString($file),
            1,
        );

        return $metrics;
    }

    #[Test]
    public function itPutsAMethodFindingWithoutClassOrNamespaceNodeOnTheRoot(): void
    {
        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forMethod('App', 'Service', 'calculate'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        $root = new HtmlTreeNode('<project>', HtmlFindingPartitioner::ROOT, 'project');

        self::assertSame(['' => [$finding]], $this->partitioner->partition([$finding], ['' => $root], FileNamespaceIndex::fromRepository(null)));
    }

    #[Test]
    public function itRefusesToDropAFindingWhenNotEvenTheRootNodeExists(): void
    {
        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forMethod('App', 'Service', 'calculate'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
        );

        $this->expectException(LogicException::class);

        $this->partitioner->partition([$finding], [], FileNamespaceIndex::fromRepository(null));
    }

    #[Test]
    public function itPartitionsFindingsAcrossMultipleFilesAndTypes(): void
    {
        $classAPath = SymbolPath::forClass('App\\A', 'ClassA');
        $classBPath = SymbolPath::forClass('App\\B', 'ClassB');
        $classASubject = MetricSubject::declaration(DeclarationPath::of($classAPath, RelativePath::fromString('src/A/ClassA.php'), DeclarationOrdinal::fromRank(0)));
        $classBSubject = MetricSubject::declaration(DeclarationPath::of($classBPath, RelativePath::fromString('src/B/ClassB.php'), DeclarationOrdinal::fromRank(0)));
        $classA = new HtmlTreeNode('ClassA', 'App\\A\\ClassA', 'class', $classASubject->toCanonical());
        $classB = new HtmlTreeNode('ClassB', 'App\\B\\ClassB', 'class', $classBSubject->toCanonical());

        $v1 = self::finding(
            location: new Location(RelativePath::fromString('src/A/ClassA.php'), 10),
            symbolPath: SymbolPath::forClass('App\\A', 'ClassA'),
            ruleName: 'complexity.ccn',
            code: 'r1',
            message: 'm1',
            severity: Severity::Error,
        );
        $v2 = self::finding(
            location: new Location(RelativePath::fromString('src/A/ClassA.php'), 20),
            symbolPath: SymbolPath::forMethod('App\\A', 'ClassA', 'foo'),
            ruleName: 'complexity.ccn',
            code: 'r2',
            message: 'm2',
            severity: Severity::Warning,
        );
        $v3 = self::finding(
            location: new Location(RelativePath::fromString('src/B/ClassB.php'), 5),
            symbolPath: SymbolPath::forClass('App\\B', 'ClassB'),
            ruleName: 'r3',
            code: 'r3',
            message: 'm3',
            severity: Severity::Warning,
        );

        $nodes = [$classASubject->toCanonical() => $classA, $classBSubject->toCanonical() => $classB];
        $metrics = new InMemoryMetricRepository();
        $metrics->addCallable(new CallableWithMetrics(
            DeclarationPath::of($v2->symbolPath, RelativePath::fromString('src/A/ClassA.php'), DeclarationOrdinal::fromRank(0)),
            0,
            CallableKind::Method,
            null,
            $classASubject->declarationPath(),
            $classASubject->declarationPath(),
            new MetricBag(),
        ));

        $result = $this->partitioner->partition([$v1, $v2, $v3], $nodes, FileNamespaceIndex::fromRepository(null), $metrics);

        self::assertCount(2, $result);
        self::assertCount(2, $result[$classASubject->toCanonical()]); // v1 (class) + v2 (method -> class)
        self::assertCount(1, $result[$classBSubject->toCanonical()]);
    }

    // --- attach() tests ---

    #[Test]
    public function itAttachesNothingWhenNoFindings(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');

        $this->partitioner->attach(
            ['App\\Service' => $node],
            [],
            new FormatterContext(),
            FileNamespaceIndex::fromRepository(null),
        );

        self::assertSame([], $node->findings);
    }

    #[Test]
    public function itFormatsFindingDataOnAttach(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
            metricValue: 15,
            recommendation: 'Split the method',
        );

        // ADR 0015 Phase 4: basePath no longer participates in path
        // rendering; FormatterContext::relativizePath emits Location::$file
        // verbatim (the VO is already project-relative).
        $this->partitioner->attach(
            ['App\\Service' => $node],
            ['App\\Service' => [$finding]],
            new FormatterContext(),
            FileNamespaceIndex::fromRepository(null),
        );

        self::assertCount(1, $node->findings);
        $v = $node->findings[0];
        self::assertSame('complexity.ccn', $v['rule']);
        self::assertSame('complexity.ccn', $v['code']);
        self::assertSame('Too complex', $v['message']);
        self::assertSame('Split the method', $v['recommendation']);
        self::assertSame('warning', $v['severity']);
        self::assertSame(15, $v['metricValue']);
        self::assertSame('App\\Service', $v['symbol']);
        self::assertSame('src/Service.php', $v['file']);
        self::assertSame(10, $v['line']);
    }

    #[Test]
    public function itPreservesCanonicalSubjectAndOccurrenceInHtmlPayload(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');
        $logical = SymbolPath::forMethod('App', 'Service', 'run');
        $subject = MetricSubject::declaration(DeclarationPath::of($logical, RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0)));
        $occurrence = OccurrenceKey::semantic('test', ['id' => 1, 'view' => 'roles']);
        $finding = new Finding(new Location(RelativePath::fromString('src/Service.php'), 10), $subject, $logical, 'r', 'r', 'message', Severity::Warning, occurrenceKey: $occurrence);

        $this->partitioner->attach(['App\\Service' => $node], ['App\\Service' => [$finding]], new FormatterContext(), FileNamespaceIndex::fromRepository(null));

        self::assertSame($subject->toCanonical(), $node->findings[0]['subject']);
        self::assertSame('roles', $node->findings[0]['view']);
        self::assertSame($occurrence->value, $node->findings[0]['occurrence']);
        self::assertSame($logical->toString(), $node->findings[0]['symbol']);
    }

    #[Test]
    public function itKeepsDuplicateLogicalDeclarationsAsDistinctHtmlPayloadRows(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');
        $logical = SymbolPath::forMethod('App', 'Service', 'run');
        $firstSubject = MetricSubject::declaration(
            DeclarationPath::of($logical, RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0)),
        );
        $secondSubject = MetricSubject::declaration(
            DeclarationPath::of($logical, RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(1)),
        );

        $this->partitioner->attach(
            ['App\\Service' => $node],
            ['App\\Service' => [
                self::finding(
                    new Location(RelativePath::fromString('src/Service.php'), 10),
                    $logical,
                    'r',
                    'r',
                    'first declaration',
                    Severity::Warning,
                    subject: $firstSubject,
                ),
                self::finding(
                    new Location(RelativePath::fromString('src/Service.php'), 20),
                    $logical,
                    'r',
                    'r',
                    'second declaration',
                    Severity::Warning,
                    subject: $secondSubject,
                ),
            ]],
            new FormatterContext(),
            FileNamespaceIndex::fromRepository(null),
        );

        self::assertCount(2, $node->findings);
        self::assertSame(
            [$firstSubject->toCanonical(), $secondSubject->toCanonical()],
            array_column($node->findings, 'subject'),
        );
        self::assertSame([$logical->toString(), $logical->toString()], array_column($node->findings, 'symbol'));
    }

    #[Test]
    public function itNullsNanAndInfMetricValuesOnAttach(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');

        $nanFinding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'r1',
            message: 'm1',
            severity: Severity::Warning,
            metricValue: \NAN,
        );

        $infFinding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 20),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'r2',
            message: 'm2',
            severity: Severity::Warning,
            metricValue: \INF,
        );

        $this->partitioner->attach(
            ['App\\Service' => $node],
            ['App\\Service' => [$nanFinding, $infFinding]],
            new FormatterContext(),
            FileNamespaceIndex::fromRepository(null),
        );

        self::assertCount(2, $node->findings);
        self::assertNull($node->findings[0]['metricValue']);
        self::assertNull($node->findings[1]['metricValue']);
    }

    #[Test]
    public function itRefusesToAttachToAPathThatIsNotANode(): void
    {
        $node = new HtmlTreeNode('Service', 'App\\Service', 'class');

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Other.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Other'),
            ruleName: 'complexity.ccn',
            code: 'r1',
            message: 'm1',
            severity: Severity::Warning,
        );

        $this->expectException(LogicException::class);

        $this->partitioner->attach(
            ['App\\Service' => $node],
            ['App\\Other' => [$finding]],
            new FormatterContext(),
            FileNamespaceIndex::fromRepository(null),
        );
    }

    #[Test]
    public function itPublishesNullFileWhenAttachingLocationNoneLikeTheJsonReport(): void
    {
        $node = new HtmlTreeNode('NS', 'App', 'namespace');

        $finding = self::finding(
            location: Location::none(),
            symbolPath: SymbolPath::forNamespace('App'),
            ruleName: 'architecture.circular-dependency',
            code: 'arch.circular',
            message: 'Circular dependency',
            severity: Severity::Error,
        );

        $this->partitioner->attach(
            ['App' => $node],
            ['App' => [$finding]],
            new FormatterContext(),
            FileNamespaceIndex::fromRepository(null),
        );

        self::assertCount(1, $node->findings);
        self::assertNull($node->findings[0]['file']);
        self::assertNull($node->findings[0]['line']);
    }

    /** @param list<\Qualimetrix\Analysis\Finding\Contract\Location> $relatedLocations */
    private static function finding(\Qualimetrix\Analysis\Finding\Contract\Location $location, \Qualimetrix\Core\Symbol\SymbolPath $symbolPath, string $ruleName, string $code, string $message, \Qualimetrix\Analysis\Finding\Contract\Severity $severity, int|float|null $metricValue = null, array $relatedLocations = [], ?string $recommendation = null, int|float|null $threshold = null, ?\Qualimetrix\Core\Symbol\SymbolPath $dependencyTarget = null, ?\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType $dependencyType = null, ?\Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel $acceptedLevel = null, ?\Qualimetrix\Analysis\Finding\Contract\OccurrenceKey $occurrenceKey = null, ?\Qualimetrix\Core\Symbol\MetricSubject $subject = null): Finding
    {
        $subject ??= match ($symbolPath->getType()) {
            \Qualimetrix\Core\Symbol\SymbolType::File, \Qualimetrix\Core\Symbol\SymbolType::Namespace_, \Qualimetrix\Core\Symbol\SymbolType::Project => \Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbolPath),
            default => \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($symbolPath, $location->file ?? \Qualimetrix\Core\Path\RelativePath::fromString('tests/Reporting/fixture.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
        };
        return new Finding(location: $location, subject: $subject, symbolPath: $symbolPath, ruleName: $ruleName, code: $code, message: $message, severity: $severity, metricValue: $metricValue, relatedLocations: $relatedLocations, recommendation: $recommendation, threshold: $threshold, dependencyTarget: $dependencyTarget, dependencyType: $dependencyType, acceptedLevel: $acceptedLevel, occurrenceKey: $occurrenceKey);
    }

}
