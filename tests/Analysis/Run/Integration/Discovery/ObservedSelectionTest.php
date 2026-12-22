<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration\Discovery;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\EntryInspectorInterface;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionCapture;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionEvidence;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Discovery\RemovedNamespaceSurvey;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\Discovery\Selection\RootAddresses;
use Qualimetrix\Analysis\Run\Discovery\WalkRequest;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ObservedSelection::class)]
#[CoversClass(SelectedCandidate::class)]
#[CoversClass(ObservationBudget::class)]
#[CoversClass(SelectionCapture::class)]
#[CoversClass(SelectionChecks::class)]
#[CoversClass(SelectionEvidence::class)]
#[CoversClass(SelectionFacts::class)]
#[CoversClass(ProjectFiles::class)]
#[CoversClass(ProjectWalk::class)]
#[CoversClass(CandidateSelection::class)]
final class ObservedSelectionTest extends TestCase
{
    private string $dir;
    private PreparedAnalysis $fixture;
    private ProjectFilesInterface&ObservedProjectFilesInterface $service;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/qmx-selection-' . bin2hex(random_bytes(8));
        mkdir($this->dir . '/src', 0o700, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove([$this->dir, $this->dir . '-outside']);
    }

    /** @param list<string> $paths */
    private function configure(array $paths = ['src'], bool $include = false): RunConfiguration
    {
        $this->fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->dir),
            array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->dir . '/' . $path), $paths),
            ['only_rules' => ['duplication.clone'], 'include_generated' => $include, 'exclude' => [['subtree' => 'elsewhere']]],
            static function (ContainerBuilder $container): void {
                $container->getAlias(ProjectFilesInterface::class)->setPublic(true);
            },
        );
        $service = $this->fixture->container()->get(ProjectFilesInterface::class);
        self::assertInstanceOf(ProjectFilesInterface::class, $service);
        self::assertInstanceOf(ObservedProjectFilesInterface::class, $service);
        $this->service = $service;

        return $this->fixture->prepared()->runConfiguration;
    }

    #[Test]
    public function itReleasesBothPassesBeforeAnUnaffordableSecondDecision(): void
    {
        file_put_contents($this->dir . '/src/A.php', '<?php');
        $run = $this->configure();
        $capture = new SelectionCapture(new ObservationBudget(4, 50000));
        $walk = (new ProjectWalk(new EntryInspector()))->walk(new WalkRequest($run, capture: $capture));
        $input = $walk->candidates[0]->getPathname();
        $capture->candidate([$input, false, $input]);
        self::assertFalse($capture->lost);
        $capture->published(0, ['src/A.php', false, false]);
        self::assertTrue($capture->lost);
        $capture->classified('src/A.php', 'eligible');
        $capture->discard(0, 'regular-target');
        $capture->skipped('S.php', EntryKind::FileLink, $this->dir . '/S.php');
        foreach ((array) $capture as $field) {
            if (\is_array($field)) {
                self::assertSame([], $field);
            }
        }
        self::assertSame([], $capture->finish($problem));
        self::assertSame('missing-pass', $problem);
    }

    #[Test]
    public function itFundsBothRouteChecksForEmptyDirectoryAliases(): void
    {
        $deep = str_repeat('deep/', 80) . 'empty';
        mkdir($this->dir . '/' . $deep, 0o700, true);
        symlink($deep, $this->dir . '/one');
        symlink($deep, $this->dir . '/two');
        $run = $this->configure(['one', 'two']);
        $root = \strlen($this->dir);
        $alias = $root + 4;
        $target = $root + 1 + \strlen($deep);
        // Three addresses, two link flags and two written roots.
        $bytes = 6 * \PHP_MAXPATHLEN + 3 * $root + 2 * (5 * $alias + $target);
        $this->assertAdmission($run, 17, $bytes);
    }

    #[Test]
    public function itFundsTheParentOfANamedFileLinkWithoutRepeatingTheFilter(): void
    {
        $file = $this->dir . '/src/A.php';
        file_put_contents($file, '<?php');
        symlink('A.php', $this->dir . '/src/L.php');
        $run = $this->configure(['src/L.php']);
        $root = \strlen($this->dir);
        $input = \strlen($file);
        $parent = \strlen($this->dir . '/src');
        $routes = 6 * \PHP_MAXPATHLEN + 3 * ($root + $parent) + 6 * $input;
        $candidate = 7 * \PHP_MAXPATHLEN + 9 * $input + $root + 4 * \strlen('src/L.php') + 73;
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::exactly(2))->method('isGenerated')->willReturn(false);
        $service = new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter);
        $pair = $service->discoverBounded($run, 25, $routes + $candidate);
        self::assertInstanceOf(ObservedSelection::class, $pair);
        self::assertNull($pair->evidence->problem);
        $files = $service->discoverBounded($run, 25, $routes + $candidate - 1);
        self::assertInstanceOf(DiscoveredProjectFiles::class, $files);
        self::assertEquals($pair->files, $files);
    }

    #[Test]
    #[TestWith(['src'])]
    #[TestWith(['alias-with-a-longer-spelling'])]
    public function itChargesTheWinningSpellingForRepeatedSkipsAndCandidates(string $first): void
    {
        $alias = 'alias-with-a-longer-spelling';
        symlink('src', $this->dir . '/' . $alias);
        $deep = str_repeat('deep/', 80);
        mkdir($this->dir . '/src/' . $deep, 0o700, true);
        foreach (['A.php', 'B.php'] as $name) {
            file_put_contents($this->dir . '/src/' . $deep . $name, '<?php');
        }
        for ($i = 0; $i < 20; ++$i) {
            symlink('A.php', $this->dir . '/src/' . $deep . "S$i.php");
        }
        $run = $this->configure([$first, $first === 'src' ? $alias : 'src']);
        $root = \strlen($this->dir);
        $src = $root + 4;
        $other = $root + 1 + \strlen($alias);
        $bytes = 6 * \PHP_MAXPATHLEN + 3 * $root + 7 * $src + 5 * $other;
        $prefix = $this->dir . '/' . $first . '/' . $deep;
        foreach (['A.php', 'B.php'] as $name) {
            $input = \strlen($prefix . $name);
            $published = \strlen('src/' . $deep . $name);
            $physical = $root + 1 + $published;
            $bytes += 7 * \PHP_MAXPATHLEN + 8 * $input + $physical + $root + 4 * $published + 73;
        }
        for ($i = 0; $i < 20; ++$i) {
            $input = \strlen($prefix . "S$i.php");
            $published = \strlen('src/' . $deep . "S$i.php");
            $bytes += 12 * \PHP_MAXPATHLEN + 10 * $input + 2 * $root + 4 * $published + 128;
        }
        $pair = $this->assertAdmission($run, 17 + 2 * 12 + 20 * 12, $bytes);
        self::assertSame($prefix . 'A.php', $pair->files->eligibleFiles[0]->getPathname());
        self::assertSame($prefix . 'S0.php', $pair->files->skippedEntries[0]->path->value());
        self::assertCount(20, $pair->files->skippedEntries);
    }

    private function assertAdmission(RunConfiguration $run, int $entries, int $bytes): ObservedSelection
    {
        $pair = $this->service->discoverBounded($run, $entries, $bytes);
        self::assertInstanceOf(ObservedSelection::class, $pair);
        self::assertNull($pair->evidence->problem);
        foreach ([[$entries, $bytes - 1], [$entries - 1, $bytes]] as [$e, $b]) {
            $files = $this->service->discoverBounded($run, $e, $b);
            self::assertInstanceOf(DiscoveredProjectFiles::class, $files);
            self::assertEquals($pair->files, $files);
        }

        return $pair;
    }

    #[Test]
    public function itDoesNotRepeatFilteringAfterAByteRefusal(): void
    {
        file_put_contents($this->dir . '/src/A.php', '<?php');
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::once())->method('isGenerated')->willReturn(false);
        $service = new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter);
        $files = $service->discoverBounded($this->configure(), 100, 1);
        self::assertInstanceOf(DiscoveredProjectFiles::class, $files);
        self::assertCount(1, $files->eligibleFiles);
    }

    #[Test]
    public function itRetainsDecisionsButReleasesReplayAndInputs(): void
    {
        $run = $this->configure();
        $empty = $this->service->discoverObserved($run);
        self::assertNull($empty->evidence->problem);
        self::assertSame([], $empty->evidence->candidates);
        file_put_contents($this->dir . '/src/A.php', '<?php');
        file_put_contents($this->dir . '/src/B.php', "<?php\n// @generated\n");
        link($this->dir . '/src/A.php', $this->dir . '/src/C.php');
        $ordinary = $this->service->discover($run);
        $pair = $this->service->discoverObserved($run);
        self::assertEquals($ordinary, $pair->files);
        $evidence = $pair->evidence;
        self::assertNull($evidence->problem);
        self::assertSame(['eligible', 'generated', 'eligible'], array_column($evidence->candidates, 'decision'));
        self::assertSame($pair->files->scopeFacts, $evidence->facts->scopeFacts);
        self::assertSame($pair->files->selectorVerdicts, $evidence->facts->selectorVerdicts);
        self::assertNotNull($pair->files->candidates->sources);
        $roots = WeakReference::create($pair->files->candidates->sources->roots);
        $input = WeakReference::create($pair->files->eligibleFiles[0]);
        unset($pair);
        gc_collect_cycles();
        self::assertNull($roots->get());
        self::assertNull($input->get());
        self::assertSame('src/C.php', $evidence->candidates[2]->walkName);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itRetainsDiscardedNamedLinks(bool $regular): void
    {
        file_put_contents($this->dir . '/src/A.php', '<?php');
        symlink('src/A.php', $this->dir . '/L.php');
        symlink('src/A.php', $this->dir . '/M.php');
        $paths = ['L.php', 'M.php'];
        if ($regular) {
            $paths[] = 'src';
        }
        $run = $this->configure($paths);
        $pair = $this->service->discoverObserved($run);
        self::assertNull($pair->evidence->problem);
        self::assertCount(1, $pair->files->eligibleFiles);
        self::assertSame($regular ? ['regular-target', 'regular-target', 'eligible'] : ['eligible', 'earlier-link'], array_column($pair->evidence->candidates, 'decision'));
        self::assertCount(\count($paths), $pair->evidence->facts->roots);
        unlink($this->dir . '/M.php');
        self::assertFalse($pair->evidence->facts->addresses?->matches());
    }

    #[Test]
    public function itKeepsTheWinnerWhenAccessIsRestrictedDuringFiltering(): void
    {
        mkdir($this->dir . '-outside');
        file_put_contents($this->dir . '/src/A.php', '<?php');
        symlink('A.php', $this->dir . '/src/S.php');
        $result = ChildProcess::run([
            \PHP_BINARY,
            '-ddisplay_errors=stderr',
            '-derror_reporting=-1',
            '-r',
            'require "vendor/autoload.php"; $argv[1]::restrictedRoutes($argv[2]);',
            self::class,
            $this->dir,
        ], \dirname(__DIR__, 5));
        self::assertSame(0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        self::assertSame('', $result['stderr'] . $result['stdout']);
    }

    public static function restrictedRoutes(string $dir): void
    {
        $fixture = PreparedAnalysis::start(AbsolutePath::fromString($dir), [AbsolutePath::fromString($dir . '/src')], ['only_rules' => ['duplication.clone']]);
        $run = $fixture->prepared()->runConfiguration;
        $fixture->close();
        $walk = new ProjectWalk(new EntryInspector());
        $before = (new ProjectFiles($walk, new GeneratedFileFilter()))->discoverBounded($run, 1000, 1000000);
        self::assertInstanceOf(ObservedSelection::class, $before);
        self::assertNull($before->evidence->problem);
        // Load the assertions before restricting access to a sibling of the fixture.
        self::assertNotNull($before->files->candidates->sources);
        self::assertFalse($before->evidence->candidates[0]->linkFlags[0]);
        self::assertStringContainsString('src/A.php', $before->files->eligibleFiles[0]->getPathname());
        self::assertSame(1, \count($before->files->eligibleFiles));
        $filter = new class ($dir . '-outside') implements GeneratedFileFilterInterface {
            public int $calls = 0;

            public function __construct(private string $allowed) {}

            public function isGenerated(SplFileInfo $file): bool
            {
                ++$this->calls;
                TestCase::assertNotFalse(ini_set('open_basedir', $this->allowed));

                return false;
            }
        };
        $pair = (new ProjectFiles($walk, $filter))->discoverBounded($run, 1000, 1000000);
        self::assertInstanceOf(ObservedSelection::class, $pair);
        self::assertSame(1, $filter->calls);
        self::assertSame($dir . '/src/A.php', $pair->files->eligibleFiles[0]->getPathname());
        self::assertSame('unconfirmed-roots', $pair->evidence->problem);
        self::assertNotNull($pair->evidence->candidates[0]->problem());
        self::assertFalse($before->evidence->candidates[0]->stillMatches());
        self::assertSame('unconfirmed-roots', (new SelectionChecks())->recheck($before->evidence, $run->projectRoot, $run->paths, ['src/S.php']));
        $links = new RootAddresses([], [$dir . '/src/A.php' => false]);
        self::assertFalse($links->matchesObservation());

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            self::assertFalse($before->files->candidates->sources->roots->aliasesMatch());
        } finally {
            restore_error_handler();
        }
        self::assertStringContainsString('open_basedir', $warnings[0] ?? '');
    }

    #[Test]
    public function itKeepsNumericSkipNamesAndRefusesDanglingLinks(): void
    {
        symlink('src', $this->dir . '/123');
        $run = $this->configure(['.']);
        $evidence = $this->service->discoverObserved($run)->evidence;
        self::assertNull($evidence->problem);
        self::assertSame('123', $evidence->facts->walkSkips[0]['name']);
        self::assertSame(EntryKind::DirectoryLink, $evidence->facts->walkSkips[0]['kind']);
        symlink('absent', $this->dir . '/Missing.php');
        self::assertSame('unverified-skip', $this->service->discoverObserved($run)->evidence->problem);
    }

    #[Test]
    public function itDistinguishesSpecialFilesAndTheirLinksWithoutOpeningThem(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('Requires POSIX FIFOs');
        }
        self::assertTrue(posix_mkfifo($this->dir . '/src/A.php', 0o600));
        symlink('A.php', $this->dir . '/src/B.php');
        $run = $this->configure();
        $evidence = $this->service->discoverObserved($run)->evidence;
        self::assertNull($evidence->problem);
        self::assertSame([false, true], array_column($evidence->facts->walkSkips, 'link'));
        self::assertSame($evidence->facts->walkSkips[0]['target'], $evidence->facts->walkSkips[1]['target']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itReadsEachHeaderAtMostOnceAndPreservesRefusals(bool $include): void
    {
        file_put_contents($this->dir . '/src/A.php', '<?php');
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects($include ? self::never() : self::once())->method('isGenerated')->willReturn(null);
        $files = new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter);
        $pair = $files->discoverObserved($this->configure(include: $include));
        self::assertSame($include ? 'include' : 'unreadable', $pair->evidence->candidates[0]->decision);
        self::assertSame($include ? null : 'unreadable-header', $pair->evidence->problem);
        self::assertCount($include ? 0 : 1, $pair->files->skippedEntries);
        self::assertSame([], $pair->evidence->facts->walkSkips);
    }

    #[Test]
    public function itCapturesTheFundedSurveyBeyondTheGeneratedHeader(): void
    {
        $file = $this->dir . '/src/G.php';
        $header = "<?php\n// @generated\n" . str_repeat(' ', 2100);
        file_put_contents($file, $header . 'namespace Before;');
        $base = $this->configure();
        $run = new RunConfiguration(
            $base->pathExcludes,
            $base->projectRoot,
            $base->generatedFilePolicy,
            $base->projectScope,
            $base->authoredPathExcludes,
            $base->autoloadDevPolicy,
            true,
        );
        $before = $this->service->discoverObserved($run)->evidence;
        self::assertTrue($before->facts->scopeFacts->removedCode?->isKnown());
        self::assertTrue($before->facts->scopeFacts->removedCode->mayDeclare('Before'));
        file_put_contents($file, $header . 'namespace After;');
        $after = $this->service->discoverObserved($run)->evidence;
        self::assertFalse($after->facts->scopeFacts->removedCode?->mayDeclare('Before'));
        self::assertTrue($after->facts->scopeFacts->removedCode->mayDeclare('After'));
        self::assertFalse($this->service->discoverObserved($base)->evidence->facts->scopeFacts->removedCode?->isKnown());
        file_put_contents($file, $header);
        $stream = fopen($file, 'ab');
        self::assertIsResource($stream);
        try {
            self::assertTrue(ftruncate($stream, RemovedNamespaceSurvey::BYTES + 1));
        } finally {
            fclose($stream);
        }
        self::assertFalse($this->service->discoverObserved($run)->evidence->facts->scopeFacts->removedCode?->isKnown());
    }

    #[Test]
    public function itWithholdsSkipEvidenceWhenItsParentDisappearsDuringFiltering(): void
    {
        mkdir($this->dir . '/src/child');
        file_put_contents($this->dir . '/src/A.php', '<?php');
        symlink('../A.php', $this->dir . '/src/child/S.php');
        $filter = self::createStub(GeneratedFileFilterInterface::class);
        $filter->method('isGenerated')->willReturnCallback(function (): bool {
            rename($this->dir . '/src/child', $this->dir . '/elsewhere');

            return false;
        });
        $files = new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter);
        $pair = $files->discoverObserved($this->configure());
        self::assertSame('unverified-skip', $pair->evidence->problem);
        self::assertSame('src/child/S.php', $pair->evidence->facts->walkSkips[0]['name']);
        self::assertCount(1, $pair->files->eligibleFiles);
    }

    #[Test]
    public function itRefusesARegularFileReplacedByALinkDuringFiltering(): void
    {
        $file = $this->dir . '/src/A.php';
        file_put_contents($file, '<?php');
        file_put_contents($this->dir . '/target', '<?php');
        $filter = self::createStub(GeneratedFileFilterInterface::class);
        $filter->method('isGenerated')->willReturnCallback(static function () use ($file): bool {
            unlink($file);
            symlink('../target', $file);

            return false;
        });
        $files = new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter);
        $pair = $files->discoverObserved($this->configure());
        self::assertSame('changed-link', $pair->evidence->problem);
        self::assertCount(1, $pair->files->eligibleFiles);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itChecksWalkPublicationAndBothPasses(bool $parent): void
    {
        mkdir($this->dir . '/src/sub');
        mkdir($this->dir . '/elsewhere');
        $input = $this->dir . '/src/sub/A.php';
        file_put_contents($input, '<?php');
        file_put_contents($this->dir . '/src/sub/B.php', '<?php');
        file_put_contents($this->dir . '/elsewhere/A.php', '<?php');
        $run = $this->configure();
        $capture = new SelectionCapture();
        $walk = (new ProjectWalk(new EntryInspector()))->walk(new WalkRequest($run, capture: $capture));
        if ($parent) {
            rename($this->dir . '/src/sub', $this->dir . '/old');
            symlink('../elsewhere', $this->dir . '/src/sub');
            clearstatcache(true);
            $inputs = $walk->candidates;
        } else {
            $inputs = [new class ($input) extends SplFileInfo {
                private int $calls = 0;

                public function isLink(): bool
                {
                    if (++$this->calls === 2) {
                        unlink($this->getPathname());
                        symlink('B.php', $this->getPathname());
                        clearstatcache(true);
                    }

                    return parent::isLink();
                }
            }, $walk->candidates[1]];
        }
        [$selected] = CandidateSelection::capture($inputs, $run->projectRoot, $walk->selectionRoots, $capture);
        foreach (array_keys($selected) as $name) {
            $capture->classified($name, 'eligible');
        }
        $problem = null;
        $rows = $capture->finish($problem);
        self::assertSame('src/sub/A.php', $rows[0]->walkName);
        self::assertSame($parent ? 'changed-publication' : 'changed-link', $problem);
        if (!$parent) {
            self::assertSame([$input, $this->dir . '/src/sub/B.php'], [$rows[0]->regularTarget, $rows[0]->linkTarget]);
            self::assertSame('regular-target', $rows[0]->decision);
            self::assertSame(['src/sub/B.php'], array_keys($selected));
        }
        $this->expectException(LogicException::class);
        $capture->finish($problem);
    }

    #[Test]
    public function itKeepsTheOriginalSampleAfterTheRouteChanges(): void
    {
        $path = $this->dir . '/src/A.php';
        file_put_contents($path, '<?php');
        $run = $this->configure();
        $row = $this->service->discoverObserved($run)->evidence->candidates[0];
        rename($path, $path . '.old');
        symlink('A.php.old', $path);
        self::assertNull($row->problem());
    }

    #[Test]
    public function itPreservesOverlappingRootsThroughADirectoryAlias(): void
    {
        file_put_contents($this->dir . '/src/A.php', '<?php');
        symlink('src', $this->dir . '/alias');
        $run = $this->configure(['alias', 'src/A.php']);
        $pair = $this->service->discoverObserved($run);
        self::assertNull($pair->evidence->problem);
        self::assertSame([EntryKind::DirectoryLink, EntryKind::RegularFile], array_column($pair->evidence->facts->roots, 1));
        self::assertCount(1, $pair->files->eligibleFiles);
        unlink($this->dir . '/alias');
        self::assertNotNull($this->service->discoverObserved($run)->evidence->problem);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itWithholdsUnreadableWalkDecisions(bool $directory): void
    {
        $blocked = $this->dir . '/src/blocked.php';
        if ($directory) {
            mkdir($blocked);
        } else {
            touch($blocked);
        }
        $native = new EntryInspector();
        $inspector = self::createStub(EntryInspectorInterface::class);
        $inspector->method('inspect')->willReturnCallback(static fn(string $path): EntryKind => !$directory && $path === $blocked ? EntryKind::StatFailed : $native->inspect($path));
        $inspector->method('list')->willReturnCallback(static fn(string $path): ?array => $path === $blocked ? null : $native->list($path));
        $pair = (new ProjectFiles(new ProjectWalk($inspector), new GeneratedFileFilter()))->discoverObserved($this->configure());
        self::assertSame('unverified-skip', $pair->evidence->problem);
        self::assertCount(1, $pair->files->skippedEntries);
    }

    #[Test]
    #[TestWith(['missing-pass'])]
    #[TestWith(['missing-classification'])]
    #[TestWith(['missing-skip'])]
    #[TestWith(['missing-winner'])]
    #[TestWith(['eligible-order'])]
    #[TestWith(['generated-order'])]
    public function itRejectsIncompleteOrReorderedObservations(string $defect): void
    {
        foreach (['A', 'B', 'C', 'D'] as $name) {
            file_put_contents($this->dir . '/src/' . $name . '.php', $name < 'C' ? '<?php' : "<?php\n// @generated\n");
        }
        symlink('A.php', $this->dir . '/src/S.php');
        $run = $this->configure();
        $files = $this->service->discover($run);
        $capture = new SelectionCapture();
        $walk = (new ProjectWalk(new EntryInspector()))->walk(new WalkRequest($run, capture: $capture));
        if ($defect !== 'missing-pass') {
            [$selected] = CandidateSelection::capture($walk->candidates, $run->projectRoot, $walk->selectionRoots, $capture);
            foreach ($selected as $name => $file) {
                if ($defect !== 'missing-classification') {
                    $capture->classified($name, $file->getBasename() < 'C' ? 'eligible' : 'generated');
                }
            }
        }
        $altered = new DiscoveredProjectFiles(
            match ($defect) {
                'missing-winner' => [],
                'eligible-order' => array_reverse($files->eligibleFiles),
                default => $files->eligibleFiles,
            },
            $defect === 'generated-order' ? array_reverse($files->generatedExcludedFiles) : $files->generatedExcludedFiles,
            $files->namedExcluded,
            $defect === 'missing-skip' ? [] : $files->skippedEntries,
            $files->selectorVerdicts,
            $files->scopeFacts,
            $files->candidates,
        );
        self::assertSame($defect, (new SelectionChecks())->finish($run->projectRoot, $altered, $capture)->problem);
    }

    #[Test]
    #[TestWith(['parent', 'changed-target'])]
    #[TestWith(['alias', 'unconfirmed-roots'])]
    #[TestWith(['skip', 'changed-skip'])]
    #[TestWith(['outside', 'unpublished-skip'])]
    #[TestWith(['root', 'changed-root-kind'])]
    public function itChecksRoutesAfterFiltering(string $change, string $problem): void
    {
        $src = $this->dir . '/src';
        $child = $src . '/sub';
        $other = $this->dir . '/elsewhere';
        mkdir($child);
        mkdir($other);
        $skip = $change === 'skip' || $change === 'outside';
        $file = $change === 'parent' ? $child . '/A.php' : $src . '/A.php';
        file_put_contents($file, '<?php');
        file_put_contents($other . '/A.php', '<?php');
        $paths = ['src'];
        if ($skip) {
            symlink($file, $child . '/S.php');
            symlink($file, $other . '/S.php');
            if ($change === 'outside') {
                mkdir($this->dir . '-outside');
                symlink($file, $this->dir . '-outside/S.php');
            }
        } elseif ($change === 'root') {
            $paths[] = 'src/sub';
        } elseif ($change === 'alias') {
            symlink($file, $this->dir . '/L.php');
            $paths[] = 'L.php';
        }
        $run = $this->configure($paths);
        $before = $this->service->discoverObserved($run);
        self::assertNull($before->evidence->problem);
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::once())->method('isGenerated')->willReturnCallback(function () use ($change, $child, $other): bool {
            if ($change === 'alias') {
                unlink($this->dir . '/L.php');
                symlink($other . '/A.php', $this->dir . '/L.php');
            } elseif ($change === 'root') {
                rename($child, $this->dir . '/old');
                touch($child);
            } else {
                rename($child, $this->dir . '/old');
                symlink($change === 'outside' ? $this->dir . '-outside' : $other, $child);
            }

            return false;
        });
        $pair = (new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter))->discoverObserved($run);
        self::assertSame($problem, $pair->evidence->problem);
        self::assertSame($file, $pair->files->eligibleFiles[0]->getPathname());
        self::assertSame(array_column($before->evidence->candidates, 'walkName'), array_column($pair->evidence->candidates, 'walkName'));
        if ($change === 'alias') {
            self::assertSame('regular-target', $pair->evidence->candidates[1]->decision);
        }
    }
}
