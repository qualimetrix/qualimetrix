<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Discovery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootSurvey;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RootSurvey::class)]
#[CoversClass(InventoryBudget::class)]
#[CoversClass(RequiredHeaders::class)]
#[CoversClass(RootInventory::class)]
final class RootSurveyTest extends TestCase
{
    private AbsolutePath $project;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/qmx-roots-' . bin2hex(random_bytes(6));
        mkdir($root . '/src/Child', 0o700, true);
        $this->project = AbsolutePath::fromString($root)->canonicalize();
        file_put_contents($root . '/src/Child/C.php', '<?php // @generated');
        file_put_contents($root . '/src/F.php', '<?php function f() {}');
        mkdir($root . '/src/Empty');
        mkdir($root . '/src/vendor');
        file_put_contents($root . '/src/vendor/Hidden.php', '<?php');
        mkdir($root . '/src2');
        file_put_contents($root . '/src2/B.php', '<?php');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project->value());
    }

    #[Test]
    public function itCapturesOnlyTheUnionBeforeGeneratedFiltering(): void
    {
        $inventory = RootSurvey::capture($this->project, ['src/Child', 'src', 'src/Missing', 'src']);
        self::assertSame(['src/Child/C.php', 'src/F.php'], array_keys($inventory->files));
        self::assertSame([], $inventory->gaps);
        self::assertArrayHasKey('src/Empty', $inventory->directories);
        self::assertArrayNotHasKey('src/Missing', $inventory->directories);
        self::assertNull($inventory->gapAt('src/Missing'));
        self::assertSame([], RootSurvey::capture($this->project, [])->directories);
        self::assertSame(['src/Child/C.php'], array_keys(RootSurvey::capture($this->project, ['src/Child'])->files));
        self::assertSame(['src/Child/C.php', 'src/F.php', 'src2/B.php'], array_keys(RootSurvey::capture($this->project, ['.'])->files));
    }

    #[Test]
    public function itDoesNotFollowLinksOnTheRouteOrBelowTheRoot(): void
    {
        $path = $this->project->value() . '/src/Alias';
        symlink('../src2', $path);
        symlink('F.php', $path . '.md');
        symlink('F.php', $path . '.php');
        $inventory = RootSurvey::capture($this->project, ['src']);
        self::assertNull($inventory->gapAt('src/Alias.md'));
        self::assertNotNull($inventory->gapAt('src/Alias.php'));
        foreach (['src', 'src/Alias', 'src/Alias/Missing'] as $root) {
            $inventory = RootSurvey::capture($this->project, [$root]);
            self::assertNotNull($inventory->gapAt('src/Alias/Missing'));
            self::assertArrayNotHasKey('src/Alias/B.php', $inventory->files);
            self::assertNull($inventory->gapAt('src/Child'));
        }
    }

    #[Test]
    public function itRequiresTheObservedHeaderAndStableFileIdentityEvenWhenTheMarkerRemains(): void
    {
        $file = 'src/Child/C.php';
        $path = $this->project->value() . '/' . $file;
        $original = str_pad("<?php\n// @generated\n", 2048);
        file_put_contents($path, $original);
        $headers = new RequiredHeaders(RootSurvey::capture($this->project, ['src'])->files, $this->project, new GeneratedFileFilter());
        self::assertFalse($headers->isGenerated(new SplFileInfo($this->project->value() . '/src2/B.php')));
        self::assertNull($headers->verifiedClassification($file));
        self::assertTrue($headers->isGenerated(new SplFileInfo($path)));
        self::assertTrue($headers->verifiedClassification($file));
        file_put_contents($path, substr($original, 0, -1) . "\n");
        self::assertNull($headers->verifiedClassification($file));
        rename($path, $path . '.saved');
        file_put_contents($path, $original);
        self::assertNull($headers->isGenerated(new SplFileInfo($path)));
        self::assertNull($headers->verifiedClassification($file));
    }

    #[Test]
    public function itWithholdsTheEntireListingWhenEitherLimitRunsOut(): void
    {
        foreach ([new InventoryBudget(entries: 3), new InventoryBudget(bytes: 1)] as $budget) {
            $inventory = RootSurvey::capture($this->project, ['src'], $budget);
            self::assertSame([], $inventory->files);
            self::assertNotNull($inventory->gapAt('src/Child/C.php'));
        }
    }
}
