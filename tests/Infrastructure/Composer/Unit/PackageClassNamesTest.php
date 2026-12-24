<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Origin\PackageClassNames;

#[CoversClass(PackageClassNames::class)]
final class PackageClassNamesTest extends TestCase
{
    private const string PROJECT = '{"autoload":{"psr-4":{"Acme\\\\":"src/","Same\\\\":"same/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/"}}}';
    private const string INSTALLED = '{"packages":[{"install-path":"../acme/billing","autoload":{"psr-4":{"Acme\\\\Billing\\\\":"src/","Same\\\\":"src/"}}},{"install-path":"../files","autoload":{"files":["f.php"]}}]}';

    private string $root;

    protected function setUp(): void
    {
        $root = \constant('QMX_TEST_PROCESS_ROOT') . '/package-class-names-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($root . '/vendor/composer', 0o700, true));
        $this->root = (string) realpath($root);
    }

    #[Test]
    #[TestWith(['Acme\Orders\Order', true, 'the prefix of the project'])]
    #[TestWith(['Acme\Billing\Invoice', false, 'a longer prefix of a package'])]
    #[TestWith(['Acme\BillingReport', true, 'a prefix ends at a separator'])]
    #[TestWith(['Same\Thing', true, 'a tie belongs to the project'])]
    #[TestWith(['Tests\OrderTest', true, 'the development prefix'])]
    #[TestWith(['Psr\Log\LoggerInterface', false, 'no prefix at all'])]
    public function itAsksTheLongestPrefix(string $class, bool $project, string $why): void
    {
        $names = $this->names(self::PROJECT, self::INSTALLED);

        self::assertSame($project, $names->belongsToProject($class), $why);
        self::assertTrue($names->knowsPackages());
    }

    #[Test]
    public function itTakesEveryNameNoPackageOwnsWhenTheProjectDeclaresNoPrefix(): void
    {
        $names = $this->names('{}', self::INSTALLED);

        self::assertTrue($names->belongsToProject('Anything\Else'));
        self::assertFalse($names->belongsToProject('Acme\Billing\Invoice'));
    }

    #[Test]
    public function itSaysWhenNoPackageCouldBeConsulted(): void
    {
        $names = $this->names(self::PROJECT, null);

        self::assertFalse($names->knowsPackages());
        self::assertTrue($names->belongsToProject('Acme\Billing\Invoice'));
        self::assertFalse($names->belongsToProject('Psr\Log\LoggerInterface'));
    }

    private function names(string $project, ?string $installed): PackageClassNames
    {
        file_put_contents($this->root . '/composer.json', $project);
        if ($installed !== null) {
            file_put_contents($this->root . '/vendor/composer/installed.json', $installed);
        }
        $reader = new ComposerManifestReader();
        $map = new ComposerAutoloadMap($reader);
        $map->pointAt($this->root, [$this->root]);

        return new PackageClassNames($map);
    }

    /** Autoloading by classmap or `files` leaves no prefix behind, only a place. */
    #[Test]
    #[TestWith(['/vendor/acme/tool/Tool.php', false, true])]
    #[TestWith(['/legacy/Tool.php', true, false])]
    public function itAsksWhereAClassWithoutAPrefixLies(string $file, bool $project, bool $package): void
    {
        mkdir(\dirname($this->root . $file), 0o700, true);
        file_put_contents($this->root . $file, '<?php class Legacy_Tool {}');
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array(\n    'Legacy_Tool' => \$baseDir . '{$file}',\n);\n");
        $names = $this->names(self::PROJECT, self::INSTALLED);

        self::assertSame([$project, $package], [$names->belongsToProject('Legacy_Tool'), $names->belongsToPackage('Legacy_Tool')]);
        self::assertSame([false, false], [$names->belongsToProject('Nobody\Knows'), $names->belongsToPackage('Nobody\Knows')]);
    }
}
