<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration\Discovery;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\EntryKind;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionCapture;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionEvidence;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\Discovery\WalkRequest;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(ObservedSelection::class)]
#[CoversClass(SelectedCandidate::class)]
#[CoversClass(SelectionCapture::class)]
#[CoversClass(SelectionChecks::class)]
#[CoversClass(SelectionEvidence::class)]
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
        (new Filesystem())->remove($this->dir);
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
        self::assertSame($pair->files->scopeFacts, $evidence->scopeFacts);
        self::assertSame($pair->files->selectorVerdicts, $evidence->selectorVerdicts);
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
        self::assertCount(\count($paths), $pair->evidence->roots);
        unlink($this->dir . '/M.php');
        self::assertFalse($pair->evidence->addresses?->matches());
    }

    #[Test]
    public function itKeepsNumericSkipNamesAndRefusesDanglingLinks(): void
    {
        symlink('src', $this->dir . '/123');
        $run = $this->configure(['.']);
        $evidence = $this->service->discoverObserved($run)->evidence;
        self::assertNull($evidence->problem);
        self::assertSame('123', $evidence->walkSkips[0]['name']);
        self::assertSame(EntryKind::DirectoryLink, $evidence->walkSkips[0]['kind']);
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
        self::assertSame([false, true], array_column($evidence->walkSkips, 'link'));
        self::assertSame($evidence->walkSkips[0]['target'], $evidence->walkSkips[1]['target']);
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
        self::assertSame([], $pair->evidence->walkSkips);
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
        self::assertTrue($before->scopeFacts->removedCode?->isKnown());
        self::assertTrue($before->scopeFacts->removedCode->mayDeclare('Before'));
        file_put_contents($file, $header . 'namespace After;');
        $after = $this->service->discoverObserved($run)->evidence;
        self::assertFalse($after->scopeFacts->removedCode?->mayDeclare('Before'));
        self::assertTrue($after->scopeFacts->removedCode->mayDeclare('After'));
        self::assertFalse($this->service->discoverObserved($base)->evidence->scopeFacts->removedCode?->isKnown());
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
        self::assertSame('src/child/S.php', $pair->evidence->walkSkips[0]['name']);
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
                        symlink('../../elsewhere/A.php', $this->getPathname());
                        clearstatcache(true);
                    }

                    return parent::isLink();
                }
            }];
        }
        [$selected] = CandidateSelection::capture($inputs, $run->projectRoot, $walk->selectionRoots, $capture);
        foreach (array_keys($selected) as $name) {
            $capture->classified($name, 'eligible');
        }
        $problem = null;
        $rows = $capture->finish($problem);
        self::assertSame('src/sub/A.php', $rows[0]->walkName);
        self::assertSame($parent ? 'changed-publication' : 'changed-link', $problem);
        $this->expectException(LogicException::class);
        $capture->finish($problem);
    }
}
