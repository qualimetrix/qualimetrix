<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\AutoloadMappings;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(InstallRecords::class)]
#[CoversClass(AutoloadMappings::class)]
final class InstallationRecordsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-installation-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/vendor/composer', 0o700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itReadsNumericClassmapSpellingsFromComposerAfterRetry(): void
    {
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"":"src/"},"classmap":["s*"]}}');
        mkdir($this->root . '/src');
        file_put_contents($this->root . '/src/Base.php', '<?php class Base {}');
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', <<<'PHP'
            <?php return [
                '123' => $baseDir . '/src/Base.php',
                '0' => $baseDir . '/src/Base.php',
                '012' => $baseDir . '/src/Base.php',
            ];
            PHP);
        symlink($this->root, $this->root . '/alias');
        $install = $this->capture($this->root . '/alias', 'Base');
        self::assertSame(['123', '0', '012'], array_column($install->metadata['classmap'], 0));
        self::assertSame('Base', $install->answers['Base']->answer->declaredSpelling);
        self::assertArrayNotHasKey('Earlier', $install->answers);
        self::assertSame(['Earlier', 'Base'], array_column($install->metadata['placements'], 0));
    }

    #[Test]
    public function itReadsASealedInstallWithoutAnyLookupsOrManifest(): void
    {
        $directory = $this->root . str_repeat('/d', 14);
        mkdir($directory, 0o700, true);
        $install = $this->capture($directory, null);
        self::assertFalse($install->configured);
        self::assertSame([], $install->answers);
        self::assertArrayNotHasKey('placements', $install->metadata);
    }

    private function capture(string $project, ?string $request): InstallEvidence
    {
        $manifests = new ComposerManifestReader();
        $map = new ComposerAutoloadMap($manifests);
        $reader = new DeclaredSupertypeReader($map);
        $manifests->beginInvocation();
        $session = (new InstallObservation($manifests, $map, $reader))->open(new InstallLimits(100_000, 10_000_000, 10_000));
        self::assertNotNull($session);
        $manifests->read(AbsolutePath::fromString($project));
        $map->pointAt($project, [$project]);
        $attempts = $session->attempts();
        self::assertTrue($attempts->begin());
        $questions = [];
        if ($request !== null) {
            $reader->spelling('Earlier');
            $attempts->retryAfterTraitFailure();
            $questions[] = [$request, $reader->spelling($request)];
        }
        $policy = self::createStubForIntersectionOfInterfaces([LayerPolicyPreparationInterface::class, AssignmentCaptureInterface::class]);
        $policy->method('usesInstall')->willReturn(true);
        self::assertTrue($session->matches(new InstalledExternalClassSpelling($reader), $policy));
        $install = $session->seal($questions, (int) ($request !== null));
        self::assertNotNull($install);
        (new Filesystem())->remove($this->root);
        $restored = InstallRecords::decode(self::lines($install), 100_000, 10_000_000);
        self::assertSame($install->metadata, $restored->metadata);
        self::assertEquals($install, $restored);

        return $restored;
    }

    /** @return iterable<list<mixed>> */
    private static function lines(InstallEvidence $install): iterable
    {
        foreach (InstallRecords::encode($install) as $record) {
            yield RecordLine::decode(RecordLine::encode($record));
        }
    }
}
