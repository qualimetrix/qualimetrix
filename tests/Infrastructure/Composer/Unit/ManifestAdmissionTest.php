<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestDecoder;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\AutoloadMappings;
use Qualimetrix\Infrastructure\Composer\ComposerClassPathLookup;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\GeneratedClassmap;
use Qualimetrix\Infrastructure\Composer\ManifestAdmission;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use Qualimetrix\Infrastructure\Composer\Observation\InstallProof;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ManifestAdmission::class)]
final class ManifestAdmissionTest extends TestCase
{
    #[Test]
    #[TestWith([''])]
    #[TestWith(['{}'])]
    #[TestWith(['{"autoload":{"files":["","a,:{[","é","\\uD83D\\uDE80","\\\\","\\""]}}'])]
    #[TestWith(['{"autoload":{"psr-4":{"\\u0041\\\\":[false,null,[],1,{}]}}}'])]
    public function itPrechargesEvenQuotedDelimitersAndInvalidInputAtExactBoundaries(string $json): void
    {
        $root = '/project';
        $values = 1 + substr_count($json, '{') + substr_count($json, '[') + substr_count($json, ',') + substr_count($json, ':');
        $entries = 32 * $values;
        $bytes = 16 * \strlen($json) + \strlen($root) + $values * (\strlen($json) + \strlen($root) + 512);
        $exact = self::budget($entries, $bytes);
        ManifestAdmission::beforeDecode($exact, $root, $json);
        self::assertTrue($exact->valid);
        self::assertFalse($exact->reserve(0, 1));
        foreach ([self::budget($entries - 1, $bytes), self::budget($entries, $bytes - 1)] as $short) {
            try {
                ManifestAdmission::beforeDecode($short, $root, $json);
                self::fail('A short allowance must refuse before invoking the decoder.');
            } catch (DeclarationObservationUnavailable) {
                self::assertTrue($short->limitExceeded);
            }
        }
    }

    #[Test]
    public function itLeavesTheDepthLimitAndInvalidJsonDecisionWithTheDecoder(): void
    {
        $json = str_repeat('[', 520) . str_repeat(']', 520);
        ManifestAdmission::beforeDecode(self::budget(100000, 10000000), '/project', $json);
        $facts = (new ComposerManifestDecoder())->decode(AbsolutePath::fromString('/project'), $json);
        self::assertSame('invalid-json', $facts->issues[0]->kind->value);
    }

    #[Test]
    public function itRefusesOverflowBeforeMultiplication(): void
    {
        foreach ([[2, 0], [0, 2]] as [$entries, $bytes]) {
            $budget = self::budget(\PHP_INT_MAX, \PHP_INT_MAX);
            try {
                $budget->requireCopies(\PHP_INT_MAX, $entries, $bytes);
                self::fail('A product that cannot fit must be refused.');
            } catch (DeclarationObservationUnavailable) {
                self::assertTrue($budget->limitExceeded);
            }
        }
    }

    #[Test]
    public function itAdmitsBothSectionsBeforeCombiningOverlappingPrefixesAndDuplicatePaths(): void
    {
        $facts = (new ComposerManifestDecoder())->decode(AbsolutePath::fromString('/project'), json_encode([
            'autoload' => ['psr-4' => ['P\\' => ['one', 'two']]],
            'autoload-dev' => ['psr-4' => ['P\\' => ['two', 'dev'], '' => 'more']],
        ], \JSON_THROW_ON_ERROR));
        // Three prefixes and five paths before combining, including both occurrences of "two".
        $entries = 2 + 8 * 8;
        $bytes = 8 * (2 + 2 + 3 + 3 + 3 + 3 + 4);
        ManifestAdmission::beforeMerge(self::budget($entries, $bytes), $facts);
        self::assertSame(['P\\' => ['one', 'two', 'dev'], '' => ['more']], $facts->psr4Roots());
        foreach ([self::budget($entries - 1, $bytes), self::budget($entries, $bytes - 1)] as $short) {
            try {
                ManifestAdmission::beforeMerge($short, $facts);
                self::fail('Deduplication must not hide an unadmitted occurrence.');
            } catch (DeclarationObservationUnavailable) {
                self::assertTrue($short->limitExceeded);
            }
        }
    }

    #[Test]
    #[TestWith([91])]
    #[TestWith([92])]
    #[TestWith([93])]
    public function itKeepsTheInheritedManifestIndexSeparateAndReservesTheColdCacheWrite(int $entries): void
    {
        $root = sys_get_temp_dir() . '/qmx_manifest_' . bin2hex(random_bytes(8));
        mkdir($root . '/nested', 0o700, true);
        try {
            file_put_contents($root . '/composer.json', '{}');
            file_put_contents($root . '/nested/composer.json', '{}');
            $live = new ComposerManifestReader();
            $parent = AbsolutePath::fromString($root);
            $nested = AbsolutePath::fromString($root . '/nested');
            $known = $live->read($parent);
            $budget = self::budget($entries, 1000000);
            $cold = $live->isolated(new InstallInputs(new InstallProof($budget), true));
            self::assertSame($known, $cold->read($parent));
            // Two resolutions, one manifest join, 21 input slots, 64 decoder slots, four proof slots and one cache slot.
            try {
                $cold->read($nested);
                self::assertSame(93, $entries);
            } catch (DeclarationObservationUnavailable) {
                self::assertLessThan(93, $entries);
                self::assertTrue($budget->limitExceeded);
            }
            $snapshots = new ReflectionProperty($live, 'snapshots');
            self::assertCount(1, $snapshots->getValue($live));
            self::assertCount($entries === 93 ? 1 : 0, $snapshots->getValue($cold));
            file_put_contents($root . '/nested/composer.json', '{"name":"changed"}');
            self::assertSame('changed', $live->read($nested)->name);
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    #[Test]
    public function itWritesOnlyNewDirectoryListingsInTheIsolatedLookup(): void
    {
        $root = sys_get_temp_dir() . '/qmx_lookup_' . bin2hex(random_bytes(8));
        mkdir($root . '/child', 0o700, true);
        try {
            $live = new ComposerClassPathLookup();
            self::assertNotNull($live->existingPath($root . '/child'));
            $cold = clone $live;
            $inputs = new InstallInputs(new InstallProof(self::budget(1000, 1000000)), true);
            file_put_contents($root . '/late', '');
            self::assertNull($cold->existingPath($root . '/late', $inputs));
            self::assertNull($cold->existingPath($root . '/child/new', $inputs));
            $local = (new ReflectionProperty($cold, 'directoryEntries'))->getValue($cold);
            self::assertSame([realpath($root . '/child') => []], $local);
            file_put_contents($root . '/child/new', '');
            self::assertNotNull($live->existingPath($root . '/child/new'));
            self::assertNull($cold->existingPath($root . '/child/new', $inputs));
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    #[Test]
    public function itChargesEveryColdRootPrefixBeforeTestingMembership(): void
    {
        $path = (string) realpath(__FILE__);
        $root = \dirname($path);
        $lookup = new ComposerClassPathLookup();
        $lookup->pointAt([$root]);
        self::assertSame($path, $lookup->within($path));
        $bytes = 128 * \strlen($path) + (1 + substr_count($path, '/')) * \PHP_MAXPATHLEN;
        $cold = clone $lookup;
        self::assertSame($path, $cold->within($path, new InstallInputs(new InstallProof(self::budget(10000, $bytes)), true)));

        $roots = [];
        for ($i = 0; $i < 128; ++$i) {
            $roots[] = $path . $i;
        }
        $lookup->pointAt([...$roots, $root]);
        self::assertSame($path, $lookup->within($path));
        $cold = clone $lookup;
        $budget = self::budget(10000, $bytes);
        try {
            $cold->within($path, new InstallInputs(new InstallProof($budget), true));
            self::fail('Cold placement must pay for each root before constructing its prefix.');
        } catch (DeclarationObservationUnavailable) {
            self::assertTrue($budget->limitExceeded);
        }
        self::assertSame($path, $lookup->within($path));
    }

    #[Test]
    #[TestWith([2, false])]
    #[TestWith([3, false])]
    #[TestWith([4, true])]
    public function itStopsBeforeTheFirstUnadmittedClassmapInsertion(int $remaining, bool $firstInserted): void
    {
        $root = sys_get_temp_dir() . '/qmx_map_' . bin2hex(random_bytes(8));
        mkdir($root . '/vendor/composer', 0o700, true);
        $root = (string) realpath($root);
        try {
            file_put_contents($root . '/composer.json', '{}');
            file_put_contents($root . '/first.php', '<?php');
            file_put_contents($root . '/second.php', '<?php');
            file_put_contents($root . '/vendor/composer/autoload_classmap.php', '<?php return ["First" => "first.php", "Second" => "second.php"];');
            $reader = new ComposerManifestReader();
            $reader->read(AbsolutePath::fromString($root));
            $lookup = new ComposerClassPathLookup();
            $lookup->pointAt([$root]);
            $vendor = $root . '/vendor';
            self::assertSame($vendor, $lookup->existingPath($vendor));
            // Warm index: 12 base, two resolutions, five metadata path operations,
            // nine for missing installed.json, 20 for the file and four for its AST items.
            $budget = self::budget(52 + 4 * substr_count($vendor, '/') + $remaining, 1000000);
            $inputs = new InstallInputs(new InstallProof($budget), true);
            $map = new AutoloadMappings(new GeneratedClassmap(), new NullLogger());
            try {
                $map->load($reader->isolated($inputs), $lookup, $inputs);
                self::fail('The second map must stop on proof or insertion overflow.');
            } catch (DeclarationObservationUnavailable) {
                self::assertTrue($budget->limitExceeded);
            }
            $entries = (new ReflectionProperty($map, 'classmap'))->getValue($map);
            self::assertSame($firstInserted ? ['First' => 'first.php'] : [], $entries);
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    private static function budget(int $entries, int $bytes): InstallBudget
    {
        return new InstallBudget(new InstallLimits($entries, $bytes, 1000000));
    }
}
