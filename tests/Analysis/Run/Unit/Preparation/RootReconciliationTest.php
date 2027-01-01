<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Preparation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Observation\RootCheck;
use Qualimetrix\Analysis\Run\Preparation\CollectionRequests;
use Qualimetrix\Analysis\Run\Preparation\RootReconciliation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(RootReconciliation::class)]
final class RootReconciliationTest extends TestCase
{
    private AbsolutePath $project;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/qmx-reconcile-' . bin2hex(random_bytes(6));
        mkdir($root);
        $this->project = AbsolutePath::fromString($root)->canonicalize();
        file_put_contents($root . '/A.php', '<?php function a() {}');
        file_put_contents($root . '/B.php', "<?php\n// @generated");
        file_put_contents($root . '/C.php', '<?php class C {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project->value());
    }

    /**
     * @param non-empty-list<string> $roots
     * @param list<string> $winners
     */
    private function start(array $roots = ['.'], GeneratedFilePolicy $policy = GeneratedFilePolicy::Include, array $winners = []): RootCheck
    {
        $check = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), $roots, $policy, $this->project);
        $files = [];
        foreach ($winners as $name) {
            $files[$name] = new SplFileInfo($check->initial->files[$name]['canonicalPath']);
        }
        $check->candidates($files);

        return $check;
    }

    private function read(string $path): SourceOutcome
    {
        $file = new SplFileInfo($path);
        $slot = SourceReader::capture('test', 0, $file, $this->project);
        self::assertIsString((new SourceReader())->read($file, $slot, $proof));
        self::assertNotNull($proof);
        $answer = SourceOutcome::forResult($slot, null, $proof);
        self::assertNotNull($answer);

        return $answer;
    }

    #[Test]
    public function itUsesAStableFileAncestorOnlyToProveTheDirectoryCannotExist(): void
    {
        foreach (['A.php', 'B.php'] as $name) {
            $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), [$name . '/child'], GeneratedFilePolicy::Exclude, $this->project);
            $file = new SplFileInfo($this->project->value() . '/' . $name);
            $path = RelativePath::fromString($name);
            $roots->candidates([$name => $file]);
            $roots->selected([$file], [$path]);
            self::assertSame([], $roots->requestedSources());
            foreach ([new AnalysisCoverage([$path], [], []), new AnalysisCoverage([], [$path], []), new AnalysisCoverage([], [], [], [$path])] as $coverage) {
                $check = new RootReconciliation($roots, $roots->resurvey());
                $check->reconcile($coverage, []);
                self::assertSame([], $check->routes->gaps);
                self::assertNull($check->routes->incomplete);
                self::assertSame(['.' => true], $check->routes->directories);
                self::assertSame([], $check->files);
            }
        }
    }

    #[Test]
    public function itDoesNotRequestPlacementProofForAnAncestorDeliveredThroughADirectoryAlias(): void
    {
        $project = $this->project->value();
        mkdir($project . '/src');
        rename($project . '/A.php', $project . '/src/A.php');
        symlink('src', $project . '/alias');
        $name = 'src/A.php';
        $file = new SplFileInfo($project . '/alias/A.php');
        $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), [$name . '/child'], GeneratedFilePolicy::Include, $this->project);
        $roots->candidates([$name => $file]);
        $path = RelativePath::fromString($name);
        $roots->selected([$file], [$path]);
        self::assertSame([], $roots->requestedSources());
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage([$path], [], []), []);
        self::assertSame([], $check->routes->gaps);
        self::assertSame([], $check->files);
        self::assertArrayNotHasKey($name . '/child', $check->routes->directories);
    }

    #[Test]
    public function itWithholdsAbsenceWhenAFileAncestorAppearsDisappearsOrIsReplaced(): void
    {
        $path = $this->project->value() . '/A.php';
        $roots = $this->start(['A.php/child']);
        rename($path, $path . '.saved');
        $missing = $this->start(['A.php/child']);
        $removed = $roots->resurvey();
        copy($path . '.saved', $path);
        $replaced = $roots->resurvey();
        unlink($path);
        symlink('C.php', $path);
        $linked = $roots->resurvey();
        unlink($path);
        mkdir($path);
        foreach ([[$roots, $removed], [$roots, $replaced], [$missing, $replaced], [$roots, $linked], [$roots, $roots->resurvey()]] as [$before, $after]) {
            $check = new RootReconciliation($before, $after);
            $check->reconcile(new AnalysisCoverage([], [], []), []);
            self::assertTrue($check->routes->uncertain('A.php/child'));
            self::assertSame([], $check->files);
        }
    }

    #[Test]
    public function itStillChecksPlacementInsideAnOverlappingOuterRoot(): void
    {
        $roots = $this->start(['A.php/child', '.'], winners: ['A.php']);
        $file = new SplFileInfo($this->project->value() . '/A.php');
        $path = RelativePath::fromString('A.php');
        $roots->selected([$file], [$path]);
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage([$path], [], []), [$file->getPathname() => $this->read($file->getPathname())]);
        self::assertSame('analyzed', $check->files['A.php']);
        self::assertSame([], $check->routes->gaps);
    }

    #[Test]
    public function itSeparatesVerifiedGeneratedAndOmittedFilesFromFunctionOnlyInputs(): void
    {
        $roots = $this->start(policy: GeneratedFilePolicy::Exclude, winners: ['A.php', 'B.php']);
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $roots->selected([new SplFileInfo($a)], [RelativePath::fromString('A.php')]);
        $discovery = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()));
        self::assertInstanceOf(ProjectFiles::class, $discovery);
        $headers = $discovery->generatedFilter;
        self::assertFalse($headers->isGenerated(new SplFileInfo($a)));
        self::assertTrue($headers->isGenerated(new SplFileInfo($roots->initial->files['B.php']['canonicalPath'])));
        $answer = $this->read($a);
        $coverage = new AnalysisCoverage([RelativePath::fromString('A.php')], [RelativePath::fromString('B.php')], []);
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile($coverage, [$a => $answer]);
        self::assertEquals(['A.php' => 'analyzed', 'B.php' => 'generated', 'C.php' => 'omitted'], $check->files);
        self::assertSame([], $check->routes->gaps);
    }

    #[Test]
    public function itRejectsAFifoSubstitutedAfterTheLastSurvey(): void
    {
        if (!\function_exists('posix_mkfifo') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires FIFO and an alarm to bound the blocking-open regression.');
        }
        $roots = $this->start(winners: ['A.php']);
        $path = $roots->initial->files['A.php']['canonicalPath'];
        $a = RelativePath::fromString('A.php');
        $roots->selected([new SplFileInfo($path)], [$a]);
        $answer = $this->read($path);
        $check = new RootReconciliation($roots, $roots->resurvey());
        unlink($path);
        self::assertTrue(posix_mkfifo($path, 0o600));
        pcntl_alarm(5);
        try {
            $check->reconcile(new AnalysisCoverage([$a], [], []), [$path => $answer]);
        } finally {
            pcntl_alarm(0);
        }
        self::assertArrayHasKey('A.php', $check->routes->gaps);
        self::assertArrayNotHasKey('A.php', $check->files);
    }

    #[Test]
    public function itWithholdsMissingAncestorsForTransientAnalyzedAndGeneratedFiles(): void
    {
        $roots = $this->start(['gone/nested', 'also-gone', 'stable']);
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage(
            [RelativePath::fromString('gone/nested/A.php'), RelativePath::fromString('unrelated/B.php')],
            [RelativePath::fromString('also-gone/C.php')],
            [],
        ), []);
        self::assertEqualsCanonicalizing(['gone', 'also-gone'], array_keys($check->routes->gaps));
        self::assertSame([], $check->files);
    }

    #[Test]
    public function itDetectsTransientInputsUnderStableDirectoriesAndRespectsTheFloor(): void
    {
        $roots = $this->start();
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage(
            [RelativePath::fromString('X.php'), RelativePath::fromString('vendor/X.php')],
            [RelativePath::fromString('Y.php')],
            [],
            [RelativePath::fromString('Z.php')],
        ), []);
        self::assertEqualsCanonicalizing(['X.php', 'Y.php', 'Z.php'], array_keys($check->routes->gaps));
        self::assertSame('omitted', $check->files['A.php']);
    }

    #[Test]
    public function itLimitsInputRequestsAndPreservesEarlierVerifiedFiles(): void
    {
        $roots = new RootCheck(
            self::createStub(LayerPolicyPreparationInterface::class),
            ['.'],
            GeneratedFilePolicy::Include,
            $this->project,
            new InventoryBudget(entries: 1),
        );
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $b = $roots->initial->files['B.php']['canonicalPath'];
        $paths = [RelativePath::fromString('A.php'), RelativePath::fromString('B.php')];
        $roots->candidates(['A.php' => new SplFileInfo($a), 'B.php' => new SplFileInfo($b)]);
        $roots->selected([new SplFileInfo($a), new SplFileInfo($b)], $paths);
        self::assertSame([$a => true], $roots->requestedSources());
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage($paths, [], []), [$a => $this->read($a)]);
        self::assertSame('analyzed', $check->files['A.php']);
        self::assertStringContainsString('Required candidates: entry limit', $check->routes->gaps['B.php']);
        self::assertArrayNotHasKey('B.php', $check->files);
    }

    #[Test]
    public function itCannotCertifyAbsenceAfterLosingATransientWinner(): void
    {
        $roots = new RootCheck(
            self::createStub(LayerPolicyPreparationInterface::class),
            ['.'],
            GeneratedFilePolicy::Include,
            $this->project,
            new InventoryBudget(entries: 0),
        );
        $roots->candidates(['gone/A.php' => new SplFileInfo($this->project->value() . '/alias/A.php')]);
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage([], [], []), []);
        self::assertTrue($check->routes->uncertain('gone'));
        self::assertStringContainsString('entry limit', $check->routes->gaps['.']);
        self::assertNull($check->routes->incomplete);
        self::assertSame([], $check->files);
    }

    #[Test]
    public function itChargesCandidateAndHeaderIndexesSeparately(): void
    {
        $roots = new RootCheck(
            self::createStub(LayerPolicyPreparationInterface::class),
            ['.'],
            GeneratedFilePolicy::Exclude,
            $this->project,
            new InventoryBudget(entries: 1),
        );
        $files = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()));
        self::assertInstanceOf(ProjectFiles::class, $files);
        $file = new SplFileInfo($roots->initial->files['B.php']['canonicalPath']);
        $roots->candidates(['B.php' => $file]);
        self::assertTrue($files->generatedFilter->isGenerated($file));
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage([], [RelativePath::fromString('B.php')], []), []);
        self::assertSame('generated', $check->files['B.php']);
        self::assertSame([], $check->routes->gaps);
    }

    #[Test]
    public function itIdentifiesAnUnfundedHeaderWithoutLosingAnEarlierProof(): void
    {
        $roots = new RootCheck(
            self::createStub(LayerPolicyPreparationInterface::class),
            ['.'],
            GeneratedFilePolicy::Exclude,
            $this->project,
            headerBudget: new InventoryBudget(entries: 1),
        );
        $files = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()));
        self::assertInstanceOf(ProjectFiles::class, $files);
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $b = $roots->initial->files['B.php']['canonicalPath'];
        $roots->candidates(['A.php' => new SplFileInfo($a), 'B.php' => new SplFileInfo($b)]);
        self::assertFalse($files->generatedFilter->isGenerated(new SplFileInfo($a)));
        self::assertTrue($files->generatedFilter->isGenerated(new SplFileInfo($b)));
        $paths = [RelativePath::fromString('A.php')];
        $roots->selected([new SplFileInfo($a)], $paths);
        $check = new RootReconciliation($roots, $roots->resurvey());
        $check->reconcile(new AnalysisCoverage($paths, [RelativePath::fromString('B.php')], []), [$a => $this->read($a)]);
        self::assertSame('analyzed', $check->files['A.php']);
        self::assertStringContainsString('Required headers: entry limit', $check->routes->gaps['B.php']);
        self::assertArrayNotHasKey('B.php', $check->files);
    }

    #[Test]
    public function itWithholdsFilesBelowAFailedDirectoryAndKeepsItsSibling(): void
    {
        mkdir($this->project->value() . '/unstable');
        file_put_contents($this->project->value() . '/unstable/F.php', '<?php');
        $roots = $this->start();
        $check = new RootReconciliation($roots, $roots->resurvey());
        $failure = new AnalysisFailure(RelativePath::fromString('unstable'), AnalysisFailureKind::UnreadableDirectory, 'directory');
        $check->reconcile(new AnalysisCoverage([], [], [$failure]), []);
        self::assertSame(['unstable'], array_keys($check->routes->gaps));
        self::assertArrayNotHasKey('unstable/F.php', $check->files);
        self::assertSame('omitted', $check->files['C.php']);
    }

    #[Test]
    public function itBoundsMergingGapsBeforeRetainingTheNextRoute(): void
    {
        $roots = $this->start();
        $final = new RootInventory([], [], ['left' => 'unknown', 'right' => 'unknown']);
        foreach (['entry limit' => new InventoryBudget(entries: 1), 'path byte limit' => new InventoryBudget(bytes: 5)] as $reason => $budget) {
            $check = new RootReconciliation($roots, $final, $budget);
            $check->reconcile(new AnalysisCoverage([], [], []), []);
            self::assertSame(['left'], array_keys($check->routes->gaps));
            self::assertNotNull($check->routes->incomplete);
            self::assertStringContainsString($reason, $check->routes->incomplete);
            self::assertSame([], $check->files);
        }
    }

    #[Test]
    public function itBoundsRequiredRereadsIndependentlyOfSupportingSources(): void
    {
        $roots = $this->start(winners: ['A.php']);
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $name = RelativePath::fromString('A.php');
        $roots->selected([new SplFileInfo($a)], [$name]);
        $answer = $this->read($a);
        $length = $roots->initial->files['A.php']['size'];
        foreach ([$length, $length + 1] as $bytes) {
            $check = new RootReconciliation($roots, $roots->resurvey(), new InventoryBudget(rereadBytes: $bytes));
            $check->reconcile(new AnalysisCoverage([$name], [], []), [$a => $answer]);
            self::assertSame($bytes > $length, isset($check->files['A.php']));
            self::assertSame($bytes === $length, isset($check->routes->gaps['A.php']));
            if ($bytes === $length) {
                self::assertStringContainsString('cumulative reread byte limit', $check->routes->gaps['A.php']);
            }
            self::assertSame('omitted', $check->files['C.php']);
        }
    }

    #[Test]
    public function itDoesNotBlameASeparateReadFailureOnAnEarlierRereadLimit(): void
    {
        $roots = $this->start(winners: ['A.php', 'C.php']);
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $c = $roots->initial->files['C.php']['canonicalPath'];
        $paths = [RelativePath::fromString('A.php'), RelativePath::fromString('C.php')];
        $roots->selected([new SplFileInfo($a), new SplFileInfo($c)], $paths);
        $check = new RootReconciliation($roots, $roots->resurvey(), new InventoryBudget(rereadBytes: 1));
        $check->reconcile(new AnalysisCoverage($paths, [], []), [$a => $this->read($a)]);
        self::assertStringContainsString('cumulative reread byte limit', $check->routes->gaps['A.php']);
        self::assertStringContainsString('analyzed bytes could not be reconciled', $check->routes->gaps['C.php']);
    }

    #[Test]
    public function itKeepsTheVerifiedPrefixWhenTheNextFileExceedsTheComparisonBudget(): void
    {
        $roots = $this->start(winners: ['A.php']);
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $name = RelativePath::fromString('A.php');
        $roots->selected([new SplFileInfo($a)], [$name]);
        $check = new RootReconciliation($roots, $roots->resurvey(), new InventoryBudget(entries: 2));
        $check->reconcile(new AnalysisCoverage([$name], [], []), [$a => $this->read($a)]);
        self::assertSame(['A.php' => 'analyzed'], $check->files);
        self::assertSame([], $check->routes->gaps);
        self::assertNotNull($check->routes->incomplete);
        self::assertFalse($check->routes->uncertain('A.php'));
    }

    #[Test]
    public function itPreservesARealSurveyGapAtTheProjectRoot(): void
    {
        $roots = $this->start();
        $check = new RootReconciliation($roots, new RootInventory([], [], ['.' => 'listing unavailable']), new InventoryBudget(0, 0));
        $check->reconcile(new AnalysisCoverage([], [], []), []);
        self::assertSame(['.' => 'listing unavailable'], $check->routes->gaps);
        self::assertTrue($check->routes->uncertain('A.php'));
        self::assertNull($check->routes->incomplete);
        self::assertSame([], $check->files);
    }

    #[Test]
    public function itDoesNotChargeUnrelatedFailuresOrLoseIndependentAnswers(): void
    {
        mkdir($this->project->value() . '/src');
        file_put_contents($this->project->value() . '/src/ok.php', '<?php');
        $roots = $this->start(['src', 'missing/sub']);
        $failures = [];
        foreach (range(0, 100) as $index) {
            $failures[] = new AnalysisFailure(RelativePath::fromString("src-other/$index.php"), AnalysisFailureKind::Parse, 'parse');
        }
        $failures[] = new AnalysisFailure(RelativePath::fromString('missing'), AnalysisFailureKind::UnreadableDirectory, 'directory');
        $check = new RootReconciliation($roots, $roots->resurvey(), new InventoryBudget(20, 4096));
        $check->reconcile(new AnalysisCoverage([], [], $failures), []);
        self::assertSame(['missing'], array_keys($check->routes->gaps));
        self::assertSame(['src/ok.php' => 'omitted'], $check->files);
    }

    #[Test]
    public function itReleasesTheRejectedAttemptBeforeTheNextCollection(): void
    {
        $roots = $this->start();
        $requests = new CollectionRequests($roots);
        $binding = new stdClass();
        $answer = $this->read($roots->initial->files['A.php']['canonicalPath']);
        $graph = WeakReference::create($binding);
        $row = WeakReference::create($answer);
        $requests->accept($binding, ['A.php' => $answer]);
        unset($binding, $answer);
        self::assertNotNull($graph->get());
        self::assertNotNull($row->get());
        $requests->reject('A.php');
        self::assertNull($graph->get());
        self::assertNull($row->get());
    }

    #[Test]
    public function itRequiresParserProofEvenWhenTheOriginalBytesAreRestored(): void
    {
        $roots = $this->start(winners: ['A.php']);
        $a = $roots->initial->files['A.php']['canonicalPath'];
        $roots->selected([new SplFileInfo($a)], [RelativePath::fromString('A.php')]);
        $answer = $this->read($a);
        $substitution = (new SourceReader(static fn($stream): string => str_replace('a()', 'b()', (string) stream_get_contents($stream))));
        $substitution->read(new SplFileInfo($a), $answer->slot, $proof);
        self::assertNotNull($proof);
        $changed = SourceOutcome::forResult($answer->slot, null, $proof);
        self::assertNotNull($changed);
        $failure = new AnalysisFailure(RelativePath::fromString('B.php'), AnalysisFailureKind::UnreadableFile, 'late inspection');
        $coverage = new AnalysisCoverage([RelativePath::fromString('A.php')], [], [$failure]);
        foreach ([[], [$a => $changed], [$a => $answer]] as $answers) {
            $check = new RootReconciliation($roots, $roots->resurvey());
            $check->reconcile($coverage, $answers);
            self::assertSame($answers === [$a => $answer], isset($check->files['A.php']));
            self::assertSame($answers !== [$a => $answer], isset($check->routes->gaps['A.php']));
            self::assertArrayHasKey('B.php', $check->routes->gaps);
            self::assertSame('omitted', $check->files['C.php']);
        }
    }
}
