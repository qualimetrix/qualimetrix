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

    /**
     * The place of a real file goes before every prefix.
     *
     * @param list<string> $paths
     */
    #[Test]
    #[TestWith(['Acme\Billing\Invoice', '/src/Billing/Invoice.php', ['/src'], true], 'fallback into the project')]
    #[TestWith(['Same\Thing', '/vendor/acme/billing/src/Thing.php', ['/src'], false], 'a tie, and only the package has it')]
    #[TestWith(['Acme\Billing\Invoice', '/vendor/acme/billing/src/Invoice.php', ['/'], false], 'an analysed path that holds vendor')]
    #[TestWith(['Acme\Billing\Invoice', '/vendor/acme/billing/src/Invoice.php', ['/vendor/acme/billing'], true], 'an analysed package')]
    public function itAsksWhereTheFileLies(string $class, string $file, array $paths, bool $project): void
    {
        mkdir(\dirname($this->root . $file), 0o700, true);
        is_dir($this->root . '/src') || mkdir($this->root . '/src');
        file_put_contents($this->root . $file, '<?php');
        $names = $this->names(self::PROJECT, self::INSTALLED, $paths);

        self::assertSame([$project, !$project], [$names->belongsToProject($class), $names->belongsToPackage($class)]);
    }

    /**
     * One package installed inside another, in either order of `installed.json`.
     *
     * @param list<string> $packages
     */
    #[Test]
    #[TestWith([['x/lib', 'x/lib/vendor/y/n']])]
    #[TestWith([['x/lib/vendor/y/n', 'x/lib']])]
    public function itAsksTheNearestPackage(array $packages): void
    {
        mkdir($this->root . '/vendor/x/lib/vendor/y/n', 0o700, true);
        file_put_contents($this->root . '/vendor/x/lib/vendor/y/n/Foo.php', '<?php');
        $installed = json_encode(['packages' => array_map(static fn(string $package): array => [
            'install-path' => '../' . $package,
            'autoload' => ['psr-4' => [$package === 'x/lib' ? 'Lib\\' : 'Nest\\' => '']],
        ], $packages)], \JSON_THROW_ON_ERROR);

        self::assertTrue($this->names(self::PROJECT, $installed, ['/vendor/x/lib'])->belongsToPackage('Nest\Foo'));
    }

    /** Linked from beside the project it is a package, and once analysed it is the project. */
    #[Test]
    public function itTellsALinkedPackageFromAnAnalysedOne(): void
    {
        mkdir($this->root . '/packages/billing/src', 0o700, true);
        mkdir($this->root . '/src');
        mkdir($this->root . '/vendor/acme');
        file_put_contents($this->root . '/packages/billing/src/Invoice.php', '<?php');
        self::assertTrue(symlink($this->root . '/packages/billing', $this->root . '/vendor/acme/billing'));

        self::assertTrue($this->names(self::PROJECT, self::INSTALLED, ['/src'])->belongsToPackage('Acme\Billing\Invoice'));
        self::assertTrue($this->names(self::PROJECT, self::INSTALLED, ['/src', '/packages'])->belongsToProject('Acme\Billing\Invoice'));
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

    /** @param list<string> $paths */
    private function names(string $project, ?string $installed, array $paths = ['']): PackageClassNames
    {
        file_put_contents($this->root . '/composer.json', $project);
        if ($installed !== null) {
            file_put_contents($this->root . '/vendor/composer/installed.json', $installed);
        }
        $reader = new ComposerManifestReader();
        $map = new ComposerAutoloadMap($reader);
        $map->pointAt($this->root, array_map(fn(string $path): string => $this->root . $path, $paths));

        return new PackageClassNames($map);
    }

    /** Autoloading by classmap or `files` leaves no prefix behind, only a place. */
    #[Test]
    #[TestWith(['/vendor/files/Tool.php', false, true])]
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
