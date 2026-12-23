<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredParentReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Observation\InstallFreshness;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Composer\Observation\InstallQuestions;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(InstallFreshness::class)]
#[CoversClass(InstallObservation::class)]
#[CoversClass(InstallQuestions::class)]
final class InstallFreshnessTest extends TestCase
{
    private string $root;
    private AbsolutePath $project;
    private AbsolutePath $source;
    private InstallLimits $limits;
    private ComposerManifestReader $manifests;
    private ComposerAutoloadMap $map;
    private DeclaredSupertypeReader $reader;
    private DeclaredParentReader $anchor;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-fresh-' . bin2hex(random_bytes(8));
        foreach (['app', 'first', 'second', 'deps/composer'] as $directory) {
            mkdir($this->root . '/' . $directory, 0o700, true);
        }
        file_put_contents($this->root . '/composer.json', '{"config":{"vendor-dir":"deps"},"autoload":{"psr-4":{"Lib\\\\":["first","second"]}}}');
        file_put_contents($this->root . '/second/Base.php', '<?php namespace Lib; class Base extends Hidden {}');
        file_put_contents($this->root . '/second/Hidden.php', '<?php namespace Lib; class Hidden extends Ancestor {}');
        file_put_contents($this->root . '/second/Ancestor.php', '<?php namespace Lib; class Ancestor {}');
        $this->project = AbsolutePath::fromString($this->root);
        $this->source = AbsolutePath::fromString($this->root . '/app');
        $this->limits = new InstallLimits(100_000, 20_000_000, 100_000);
        $this->manifests = new ComposerManifestReader();
        $this->map = new ComposerAutoloadMap($this->manifests);
        $this->reader = new DeclaredSupertypeReader($this->map);
        $this->anchor = new DeclaredParentReader($this->map);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itProtectsLiveFilesIncludingIsolatedReadsAndHardLinksOnBothPasses(): void
    {
        file_put_contents($this->root . '/composer.lock', '{}');
        self::assertTrue(link($this->root . '/composer.lock', $this->root . '/alias'));
        file_put_contents($this->root . '/deps/composer/installed.json', '{"packages":[]}');
        file_put_contents($this->root . '/deps/composer/autoload_classmap.php', '<?php return [];');
        $seen = [];
        $protect = static function (int $device, int $inode) use (&$seen): void {
            $seen[] = new FileIdentity($device, $inode, 0o100000);
        };
        [$install, $questions] = $this->capture(['Lib\Base'], ['Lib\Hidden'], $protect);
        $capture = $seen;
        $seen = [];
        self::assertTrue($this->fresh($install, $questions, $protect));
        foreach (['composer.json', 'alias', 'deps/composer/installed.json', 'deps/composer/autoload_classmap.php', 'second/Base.php', 'second/Hidden.php'] as $file) {
            $identity = FileIdentity::ofRegularFile(stat($this->root . '/' . $file));
            self::assertNotNull($identity);
            self::assertContainsEquals($identity, $capture, $file);
            self::assertContainsEquals($identity, $seen, $file);
        }
    }

    #[Test]
    public function itProtectsLiveSentinelsWithoutQuestionsAndIgnoresStoredProbePaths(): void
    {
        $live = $this->root . '/deps/composer/installed.json';
        $unrelated = $this->root . '/unrelated';
        touch($live);
        touch($unrelated);
        $seen = [];
        $protect = static function (int $device, int $inode) use (&$seen): void {
            $seen[] = new FileIdentity($device, $inode, 0o100000);
        };
        [$install] = $this->capture([], [], $protect);
        $identity = FileIdentity::ofRegularFile(stat($live));
        self::assertNotNull($identity);
        self::assertContainsEquals($identity, $seen);
        $seen = [];
        $facts = $install->metadata;
        $facts['files'][] = [$unrelated, 0, hash('sha256', '')];
        $forged = new InstallEvidence(true, [], [], $facts, true);
        self::assertFalse($this->fresh($forged, [], $protect));
        self::assertContainsEquals($identity, $seen);
        self::assertNotContainsEquals(FileIdentity::ofRegularFile(stat($unrelated)), $seen);
    }

    #[Test]
    public function itProtectsTheLockDuringPreflightAndTheParentBeforeReadingIt(): void
    {
        $lock = $this->root . '/composer.lock';
        touch($lock);
        $parent = $this->root . '/second/Base.php';
        $expected = FileIdentity::ofRegularFile(stat($parent));
        self::assertNotNull($expected);
        $seen = [];
        $this->manifests->beginInvocation();
        $observation = new InstallObservation($this->manifests, $this->map, $this->reader);
        $session = $observation->open($this->limits, static function (int $device, int $inode) use (&$seen, $expected, $parent): void {
            $seen[] = new FileIdentity($device, $inode, 0o100000);
            if ($device === $expected->device && $inode === $expected->inode) {
                file_put_contents($parent, '<?php namespace Lib; class Base extends Changed {}');
            }
        });
        self::assertNotNull($session);
        $this->manifests->read($this->project);
        self::assertContainsEquals(FileIdentity::ofRegularFile(stat($lock)), $seen);
        $this->anchor->pointAt($this->root, [$this->source->value()]);
        self::assertSame('Lib\Changed', $this->anchor->parentOf('Lib\Base')->parent);
        $session->abort();
    }

    #[Test]
    #[TestWith(['first/Base.php'])]
    #[TestWith(['second/Base.php'])]
    #[TestWith(['second/Hidden.php'])]
    #[TestWith(['second/Ancestor.php'])]
    #[TestWith(['second/Missing.php'])]
    #[TestWith(['second/Late.php'])]
    #[TestWith(['app/composer.json'])]
    #[TestWith(['composer.json'])]
    #[TestWith(['composer.lock'])]
    #[TestWith(['deps/composer/installed.json'])]
    #[TestWith(['deps/composer/autoload_classmap.php'])]
    public function itRechecksEveryLiveInputWithColdPlacement(string $file): void
    {
        [$install, $questions] = $this->capture(['Lib\Base', 'Lib\Missing'], [true, 'Lib\Base', 'Lib\Hidden', 'Lib\Ancestor', true, 'Lib\Late']);
        self::assertTrue($this->fresh($install, $questions));
        $target = $this->root . '/' . $file;
        if ($file === 'first/Base.php') {
            copy($this->root . '/second/Base.php', $target);
        } elseif ($file === 'second/Base.php') {
            unlink($target);
        } elseif ($file === 'composer.json') {
            file_put_contents($target, '{"config":{"vendor-dir":"other"}}');
        } else {
            file_put_contents($target, str_ends_with($file, '.php') ? '<?php namespace Lib; class Changed {}' : '{}');
        }
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itRechecksColdReferenceOnlyLookupsAndExactSourceBytes(): void
    {
        [$install, $questions] = $this->capture([], [true, 'Lib\Base', 'Lib\Hidden', 'Lib\Hidden', 'Lib\Ancestor']);
        self::assertTrue($this->fresh($install, $questions));
        $file = $this->root . '/second/Ancestor.php';
        $mtime = filemtime($file);
        self::assertIsInt($mtime);
        file_put_contents($file, '<?php namespace Lib; class ancestor {}');
        touch($file, $mtime);
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itRechecksCustomVendorClassmapPriority(): void
    {
        $classmap = $this->root . '/deps/composer/autoload_classmap.php';
        file_put_contents($classmap, '<?php return ["Lib\\\\Base" => $baseDir . "/winner.php"];');
        file_put_contents($this->root . '/winner.php', '<?php namespace Lib; class Base {}');
        file_put_contents($this->root . '/deps/composer/installed.json', '{"packages":[]}');
        [$install, $questions] = $this->capture(['Lib\Base'], []);
        self::assertSame($this->root . '/winner.php', $install->answers['Lib\Base']->path);
        self::assertTrue($this->fresh($install, $questions));
        unlink($classmap);
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itChecksMissedPackageCandidatesEvenWhenThereAreNoViews(): void
    {
        mkdir($this->root . '/deps/package');
        file_put_contents($this->root . '/deps/composer/installed.json', '{"packages":[{"install-path":"../package","autoload":{"psr-4":{"Extra\\\\":""}}}]}');
        [$install, $questions] = $this->capture(['Extra\Later'], []);
        self::assertTrue($this->fresh($install, $questions));
        file_put_contents($this->root . '/deps/package/Later.php', '<?php namespace Extra; class Later {}');
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itRecognizesAChangedManifestBeforeAnUnsupportedExpansion(): void
    {
        [$install, $questions] = $this->capture([], []);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"classmap":["f*"]}}');
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itReportsAnUninspectableLiveManifestSeparately(): void
    {
        [$install, $questions] = $this->capture([], []);
        unlink($this->root . '/composer.json');
        mkdir($this->root . '/composer.json');
        self::assertNull($this->fresh($install, $questions));
    }

    #[Test]
    public function itDoesNotReuseAnUnprovedGlobExpansion(): void
    {
        file_put_contents($this->root . '/composer.json', '{"autoload":{"classmap":["f*"]}}');
        [$install, $questions] = $this->capture([], []);
        self::assertFalse($install->reusable);
        self::assertFalse($this->fresh($install, $questions));
        mkdir($this->root . '/fourth');
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itDoesNotFollowAStoredSelectorAsAClassName(): void
    {
        [$install, $questions] = $this->capture(['Lib\Base'], []);
        $name = 'Lib\..\second\Base';
        $forged = new InstallEvidence(true, [$name => $install->answers['Lib\Base']], [$name], $install->metadata, true);
        self::assertFalse($this->fresh($forged, []));
        self::assertFalse($this->fresh($forged, [[$name, $questions[0][1]]]));
    }

    #[Test]
    public function itReplaysGraphOnlySpellingsAndDoesNotMutateTheActiveAnchor(): void
    {
        [$install, $questions] = $this->capture(['Lib\base', 'Lib\Base'], []);
        $anchor = $this->map->anchor;
        self::assertTrue($this->fresh($install, $questions));
        self::assertFalse($this->fresh($install, []));
        rename($this->root . '/second/Base.php', $this->root . '/second/base.php');
        self::assertFalse($this->fresh($install, $questions));
        self::assertSame($anchor, $this->map->anchor);
    }

    #[Test]
    public function itRechecksSentinelsWithoutQuestionsAndIgnoresTouches(): void
    {
        $path = $this->root . '/deps/composer/installed.json';
        file_put_contents($path, '{"packages":[]}');
        [$install, $questions] = $this->capture([], []);
        touch($path, time() + 10);
        self::assertTrue($this->fresh($install, $questions));
        unlink($path);
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itTreatsInsufficientParserHeadroomAsInconclusive(): void
    {
        file_put_contents($this->root . '/second/Base.php', str_repeat(' ', 90000), \FILE_APPEND);
        [$install, $questions] = $this->capture(['Lib\Base'], []);
        self::assertTrue($this->fresh($install, $questions));

        $previous = ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));
        self::assertNotFalse($previous);
        try {
            self::assertNull($this->fresh($install, $questions));
            file_put_contents($this->root . '/composer.json', "\n", \FILE_APPEND);
            self::assertFalse($this->fresh($install, $questions));
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    #[Test]
    public function itDeclinesInsufficientProofAndExhaustedWork(): void
    {
        [$install, $questions] = $this->capture(['Lib\Base'], []);
        $incomplete = new InstallEvidence(true, $install->answers, [], $install->metadata, false);
        self::assertFalse($this->fresh($incomplete, $questions));
        $this->limits = new InstallLimits(1, 1, 1);
        self::assertFalse($this->fresh($install, $questions));
    }

    #[Test]
    public function itDoesNotUseStoredPathsAsLiveInputsOrAcceptUnrelatedAnswers(): void
    {
        [$install, $questions] = $this->capture(['Lib\Base'], []);
        $facts = $install->metadata;
        $facts['project'] = [['/unrelated', []]];
        self::assertFalse($this->fresh(new InstallEvidence(true, $install->answers, [], $facts, true), $questions));
        $read = $install->answers['Lib\Base'];
        $answers = ['Lib\Base' => new InstallAnswer($read->answer, '/unrelated', $read->length, $read->digest)];
        self::assertFalse($this->fresh(new InstallEvidence(true, $answers, [], $install->metadata, true), $questions));
        self::assertFalse($this->fresh($install, [['../Base', null]]));
        self::assertFalse($this->fresh($install, [['Lib\Base', 'Lib\Other']]));
    }

    /**
     * @param list<array{string, ?string}> $questions
     * @param (Closure(int, int): void)|null $protect
     */
    private function fresh(InstallEvidence $install, array $questions, ?Closure $protect = null): ?bool
    {
        $observation = new InstallObservation($this->manifests, $this->map, $this->reader);

        return $observation->matches($this->project->value(), [$this->source->value()], $install, $questions, $this->limits, $protect);
    }

    /**
     * @param list<string> $names
     * @param list<bool|string> $demands
     * @param (Closure(int, int): void)|null $protect
     *
     * @return array{InstallEvidence, list<array{string, ?string}>}
     */
    private function capture(array $names, array $demands, ?Closure $protect = null): array
    {
        $this->manifests->beginInvocation();
        $session = (new InstallObservation($this->manifests, $this->map, $this->reader))->open($this->limits, $protect);
        self::assertNotNull($session);
        $this->manifests->read($this->project);
        $this->anchor->pointAt($this->root, [$this->source->value()]);
        self::assertTrue($session->attempts()->begin());
        $questions = [];
        foreach ($names as $name) {
            $questions[] = [$name, $this->reader->spelling($name)];
        }
        $policy = self::createStubForIntersectionOfInterfaces([LayerPolicyPreparationInterface::class, AssignmentCaptureInterface::class]);
        $policy->method('usesInstall')->willReturn(true);
        self::assertTrue($session->matches(new InstalledExternalClassSpelling($this->reader), $policy));
        $source = $session->reference();
        foreach ($demands as $question) {
            if (\is_bool($question)) {
                self::assertSame($question, $source->isConfigured());
            } else {
                $source->supertypesOf($question);
            }
        }
        $install = $session->seal($questions, 0);
        self::assertNotNull($install);

        return [$install, $questions];
    }
}
