<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterCapture;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Symfony\Component\Filesystem\Filesystem;

/** @phpstan-import-type Projection from RosterRecords */
#[CoversClass(RosterFreshness::class)]
final class RosterFreshnessTest extends TestCase
{
    private const int ENTRIES = 100000;
    private const int BYTES = 10000000;
    private string $root;
    private string $file;
    private PreparedAnalysis $fixture;
    private RunConfiguration $run;
    private ProjectFiles $files;

    /** @var Projection */
    private array $roster;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-current-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        $this->file = $this->root . '/src/A.php';
        file_put_contents($this->file, '<?php class A {}');
        touch($this->file, 1600000000);
        $this->files = new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter());
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove($this->root);
    }

    /** @param list<string> $paths */
    private function capture(array $paths = ['src'], bool $include = false): void
    {
        $this->fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->root . '/' . $path), $paths),
            [
                'only_rules' => ['duplication.clone'],
                'exclude' => [['subtree' => 'src/unused']],
                'include_generated' => $include,
            ],
        );
        $this->run = $this->fixture->prepared()->runConfiguration;
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        [$prepared] = $preparation->prepare($this->run, shouldObserveSources: true);
        $roster = RosterCapture::capture($prepared, self::ENTRIES, self::BYTES);
        self::assertNotNull($roster);
        $this->roster = RosterRecords::decode(RosterRecords::encode($roster), $roster->evidence['outcomes'], self::ENTRIES, self::BYTES);
    }

    /**
     * @phpstan-impure
     *
     * @return array{status:string,reason:?string,path:?string}
     */
    private function compare(RosterFreshness $mode = RosterFreshness::Fast): array
    {
        return $mode->compare($this->run, $this->files, $this->roster, self::ENTRIES, self::BYTES);
    }

    #[Test]
    public function itHashesChangedStatsAndVerifiesEqualSizeAndMtimeOnRequest(): void
    {
        $this->capture();
        self::assertSame(['status' => 'fresh', 'reason' => null, 'path' => null], $this->compare());
        touch($this->file, 1600000001);
        self::assertSame('fresh', $this->compare()['status']);
        file_put_contents($this->file, '<?php class B {}');
        touch($this->file, 1600000001);
        self::assertSame(['status' => 'stale', 'reason' => 'content', 'path' => 'src/A.php'], $this->compare());
        touch($this->file, 1600000000);
        self::assertSame('fresh', $this->compare()['status']);
        self::assertSame('content', $this->compare(RosterFreshness::Verify)['reason']);
    }

    #[Test]
    public function itHashesLargeGeneratedSourcesWithBoundedMemory(): void
    {
        $header = "<?php\n// @generated";
        $size = 4 * 1024 * 1024;
        file_put_contents($this->file, $header . str_repeat(' ', $size));
        $this->capture(include: true);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame('fresh', $this->compare(RosterFreshness::Verify)['status']);
        self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $before);

        file_put_contents($this->file, $header . str_repeat(' ', $size - 1) . 'x');
        self::assertSame('content', $this->compare(RosterFreshness::Verify)['reason']);
    }

    #[Test]
    public function itHashesAnInodeReplacementAndChecksLargeAndEmptyFiles(): void
    {
        file_put_contents($this->root . '/src/Empty.php', '');
        file_put_contents($this->file, '<?php //' . str_repeat('a', 150000));
        touch($this->file, 1600000000);
        $this->capture();
        self::assertSame('fresh', $this->compare(RosterFreshness::Verify)['status']);
        file_put_contents($this->root . '/replacement', '<?php //' . str_repeat('b', 150000));
        touch($this->root . '/replacement', 1600000000);
        rename($this->root . '/replacement', $this->file);
        self::assertSame('content', $this->compare()['reason']);
    }

    #[Test]
    public function itComparesAnEmptyRosterAndDetectsAdditionsAndDeletions(): void
    {
        unlink($this->file);
        $this->capture();
        self::assertSame('fresh', $this->compare()['status']);
        file_put_contents($this->file, '<?php');
        self::assertSame('stale', $this->compare()['status']);
        unlink($this->file);
        self::assertSame('fresh', $this->compare()['status']);
    }

    #[Test]
    public function itWithholdsAnExampleWhenThePublishedNameExceedsTheByteLimit(): void
    {
        $directory = $this->root . '/src/' . str_repeat('a', 128) . '/' . str_repeat('b', 128);
        mkdir($directory, 0o700, true);
        $path = $directory . '/Long.php';
        file_put_contents($path, '<?php');
        $this->capture();
        file_put_contents($path, '<?php class Longer {}');
        self::assertSame(['status' => 'stale', 'reason' => 'content', 'path' => null], $this->compare());
    }

    #[Test]
    public function itRefusesAnIndeterminateHeaderInsteadOfReportingADeletion(): void
    {
        $this->capture();
        $filter = self::createStub(GeneratedFileFilterInterface::class);
        $filter->method('isGenerated')->willReturn(null);
        $this->files = new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter);
        self::assertSame(['status' => 'indeterminate', 'reason' => 'discovery', 'path' => null], $this->compare());
    }

    #[Test]
    public function itComparesTheLiveSelectorVerdictEvenWhenCoverageIsUnchanged(): void
    {
        $this->capture();
        $this->roster['scope']['excludeSelectors'][0]['outcome'] = 'installed-writer';
        self::assertSame('scope', $this->compare()['reason']);
    }

    #[Test]
    public function itChecksWalkFailuresAndProvedParseFailuresWithoutReparsing(): void
    {
        file_put_contents($this->file, '<?php class {');
        symlink('.', $this->root . '/src/123');
        $this->capture();
        self::assertCount(2, $this->roster['failures']);
        self::assertSame('fresh', $this->compare(RosterFreshness::Verify)['status']);
        unlink($this->root . '/src/123');
        self::assertSame('stale', $this->compare()['status']);
        symlink('.', $this->root . '/src/123');
        unlink($this->file);
        self::assertSame('stale', $this->compare()['status']);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itChecksGeneratedDecisionsAndAuthoredExclusions(bool $include): void
    {
        $generated = $this->root . '/src/G.php';
        file_put_contents($generated, "<?php\n// @generated\nclass G {}");
        $this->capture(include: $include);
        self::assertSame('fresh', $this->compare(RosterFreshness::Verify)['status']);
        mkdir($this->root . '/src/unused');
        file_put_contents($this->root . '/src/unused/X.php', '<?php');
        self::assertSame('stale', $this->compare()['status']);
        (new Filesystem())->remove($this->root . '/src/unused');
        file_put_contents($generated, '<?php class G {}');
        self::assertSame('stale', $this->compare()['status']);
    }

    #[Test]
    public function itChecksBothWinningAndDiscardedAliases(): void
    {
        $alias = $this->root . '/Alias.php';
        symlink('src/A.php', $alias);
        $this->capture(['Alias.php', 'src']);
        touch($this->file, 1600000010);
        self::assertSame('fresh', $this->compare()['status']);
        copy($this->file, $this->root . '/Other.php');
        unlink($alias);
        symlink('Other.php', $alias);
        self::assertSame('stale', $this->compare()['status']);
    }

    #[Test]
    public function itRejectsChangedRootOrderAndChangedTargetsOfWinningLinks(): void
    {
        $alias = $this->root . '/Alias.php';
        symlink('src/A.php', $alias);
        mkdir($this->root . '/empty');
        $this->capture(['Alias.php', 'empty']);
        self::assertSame('fresh', $this->compare()['status']);
        $run = $this->run;
        $this->run = $run->withProjectScope($run->projectScope->narrowTo(array_reverse($run->paths)));
        self::assertSame('stale', $this->compare()['status']);
        $this->run = $run;
        copy($this->file, $this->root . '/Other.php');
        unlink($alias);
        symlink('Other.php', $alias);
        self::assertSame('stale', $this->compare()['status']);
    }

    #[Test]
    public function itNeverUsesAStoredRouteForSourceReadsOrExamples(): void
    {
        $this->capture();
        $row = SourceRecord::encode($this->roster['outcomes'][0]);
        $row[2] = '/missing/private/A.php';
        $this->roster['outcomes'][0] = SourceRecord::decode($row);
        $answer = $this->compare(RosterFreshness::Verify);
        self::assertSame('stale', $answer['status']);
        self::assertNotSame($row[2], $answer['path']);
    }

    #[Test]
    public function itDistinguishesFailedAdmissionFromMissingProofAndCoverageDrift(): void
    {
        $this->capture();
        $mode = RosterFreshness::Fast;
        self::assertSame('indeterminate', $mode->compare($this->run, $this->files, $this->roster, 1, 1)['status']);
        $base = $this->roster;
        $this->roster['inspectionFailures'][] = 'src/A.php';
        self::assertSame('proof', $this->compare()['reason']);
        $this->roster = $base;
        $this->roster['analyzedFiles'] = [];
        self::assertSame('stale', $this->compare()['status']);
        $this->roster = $base;
        $this->roster['scope']['installedConfigurationSources'] = ['foreign'];
        self::assertSame('stale', $this->compare()['status']);
        $this->roster = $base;
        $row = SourceRecord::encode($this->roster['outcomes'][0]);
        $row[6] = null;
        $this->roster['outcomes'][0] = SourceRecord::decode($row);
        self::assertSame('proof', $this->compare()['reason']);
    }

    #[Test]
    public function itDoesNotReuseARetriedCollection(): void
    {
        file_put_contents($this->root . '/src/B.php', '<?php trait T {} enum B { use T { x as y; } }');
        $this->capture();
        self::assertSame(1, $this->roster['retries']);
        self::assertSame('proof', $this->compare()['reason']);
    }
}
