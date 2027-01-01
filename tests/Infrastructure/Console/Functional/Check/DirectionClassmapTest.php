<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(CheckCommand::class)]
final class DirectionClassmapTest extends TestCase
{
    private const string POLICY = <<<'YAML'
        architecture:
          layers:
            - {name: billing, patterns: ['Corpus\Billing\**']}
            - {name: orders, patterns: ['Corpus\Orders\**']}
          allow: {billing: [orders]}
          required_roots: {src/Billing: [billing]}
          require_use:
            directions: [{from: billing, to: orders, roots: [src/Billing]}]
        YAML;
    private const string RESERVE = "\n    reserves: [{category: directions, from: billing, to: orders, reason: 'Release window'}]";
    private const string CALLER = '<?php namespace Corpus\Billing; final class Sole {public \Corpus\Orders\Order $order;}';
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-classmap-' . bin2hex(random_bytes(6));
        mkdir("$this->root/src/Billing", 0o700, true);
        mkdir("$this->root/src/Orders");
        mkdir("$this->root/src/Map");
        file_put_contents("$this->root/src/Billing/Bill.php", '<?php namespace Corpus\Billing; class Bill {}');
        file_put_contents("$this->root/src/Orders/Order.php", '<?php namespace Corpus\Orders; class Order {}');
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"Corpus\\\\":"src/"},"classmap":["src/Map/"]}}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    #[TestWith(['link', ''])]
    #[TestWith(['link', self::RESERVE])]
    #[TestWith(['link', self::RESERVE . "\nexclude: [{exact: src/Map/Sole.inc}]"])]
    #[TestWith(['node_modules', ''])]
    #[TestWith(['node_modules', self::RESERVE])]
    #[TestWith(['regular', self::RESERVE])]
    public function itCannotProveAbsenceAcrossAnUnobservedClassmapSource(string $kind, string $reserve): void
    {
        $map = "$this->root/src/Map";
        if ($kind === 'link') {
            file_put_contents("$this->root/Sole.inc", self::CALLER);
            symlink('../../Sole.inc', "$map/Sole.inc");
        } elseif ($kind === 'regular') {
            file_put_contents("$map/Sole.inc", self::CALLER);
        } else {
            mkdir("$map/$kind");
            file_put_contents("$map/$kind/Sole.php", self::CALLER);
        }
        $this->check($reserve, 4, 'unknown');
    }

    #[Test]
    #[TestWith(['psr-4', 'vendor/Sole.php'])]
    #[TestWith(['psr-4', 'Sole.inc'])]
    #[TestWith(['psr-4', 'Sole.hh'])]
    #[TestWith(['psr-4', 'Sole.PHP'])]
    #[TestWith(['psr-0', 'node_modules/Sole.php'])]
    #[TestWith(['psr-0', 'Sole.inc'])]
    #[TestWith(['psr-0', 'Sole.hh'])]
    #[TestWith(['psr-0', 'Sole.PHP'])]
    public function itCannotProveAbsenceAcrossAnOptimizedAutoloadSource(string $kind, string $file): void
    {
        $autoload = ['psr-4' => ['Corpus\\' => 'src/']];
        $base = "$this->root/src/Billing";
        if ($kind === 'psr-0') {
            $autoload['psr-0'] = ['Corpus\\' => 'legacy/'];
            $base = "$this->root/legacy/Corpus/Billing";
        }
        file_put_contents("$this->root/composer.json", json_encode(['autoload' => $autoload], \JSON_THROW_ON_ERROR));
        $parent = \dirname("$base/$file");
        if (!is_dir($parent)) {
            mkdir($parent, 0o700, true);
        }
        $source = str_contains($file, '/') ? str_replace('Billing;', 'Billing\\' . \dirname($file) . ';', self::CALLER) : self::CALLER;
        file_put_contents("$base/$file", $source);
        $this->check('', 4, 'unknown', $kind);
    }

    #[Test]
    #[TestWith(['{"classmap":["src"]}'])]
    #[TestWith(['{"psr-0":{"Corpus\\\\":"src"}}'])]
    public function itExplainsWhyCoveredPathsAloneDoNotProveAbsence(string $autoload): void
    {
        file_put_contents("$this->root/composer.json", '{"autoload":' . $autoload . '}');
        $this->check(self::RESERVE, 4, 'unknown', 'PSR-4');
    }

    #[Test]
    #[TestWith(['vendor'])]
    #[TestWith(['.git'])]
    #[TestWith(['node_modules'])]
    public function itCannotProveAbsenceAtTheProjectRootEvenWhenThePrunedDirectoryIsEmpty(string $directory): void
    {
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"Corpus\\\\":""}}}');
        $policy = "paths: [.]\n" . self::POLICY;
        $this->check('', 2, 'unused', policy: $policy);
        mkdir("$this->root/$directory");
        $this->check('', 4, 'unknown', 'directory excluded from discovery', $policy);
        $this->check(self::RESERVE, 4, 'unknown', 'directory excluded from discovery', "exclude: [{exact: $directory}]\n" . $policy);
        $this->check('', 4, 'unknown', 'directory was not scanned', "paths: [src]\n" . self::POLICY);
    }

    #[Test]
    public function itRequiresTheProofMappingToBeInTheSelectedPolicy(): void
    {
        file_put_contents("$this->root/composer.json", '{"autoload":{"classmap":["src"]},"autoload-dev":{"psr-4":{"Corpus\\\\":"src/"}}}');
        $this->check(self::RESERVE, 4, 'unknown', 'PSR-4');
        $this->check(self::RESERVE . "\ninclude_autoload_dev: true", 0, 'exempt');
    }

    #[Test]
    public function itKeepsAnInvariantInternalWitnessWithoutAPsrFourMap(): void
    {
        file_put_contents("$this->root/composer.json", '{"autoload":{"classmap":["src"]}}');
        file_put_contents("$this->root/src/Billing/Bill.php", '<?php namespace CORPUS\BILLING; class BILL {public \CORPUS\ORDERS\ORDER $order;}');
        file_put_contents("$this->root/src/Orders/Order.php", '<?php namespace CORPUS\ORDERS; class ORDER {}');
        $policy = str_replace(['Corpus\Billing', 'Corpus\Orders'], ['CORPUS\BILLING', 'CORPUS\ORDERS'], self::POLICY);
        $this->check('', 0, 'witnessed', policy: $policy);
        $this->check(self::RESERVE, 2, 'witnessed', policy: $policy);
    }

    #[Test]
    public function itStillRecognizesClosedPopulationsAndVerifiedSites(): void
    {
        mkdir("$this->root/node_modules");
        $this->check('', 2, 'unused');
        $this->check(self::RESERVE, 0, 'exempt');
        file_put_contents("$this->root/src/Map/Sole.php", self::CALLER);
        $this->check('', 0, 'witnessed');
        $this->check(self::RESERVE, 2, 'witnessed');
    }

    #[Test]
    public function itLeavesStrictRequiredRootsIndependentWhenTheAuditIsOff(): void
    {
        mkdir("$this->root/src/Map/vendor");
        file_put_contents("$this->root/Sole.inc", self::CALLER);
        symlink('../../Sole.inc', "$this->root/src/Map/Sole.inc");
        $this->check('', 0, null);
    }

    private function check(string $reserve, int $exit, ?string $status, ?string $reason = null, string $policy = self::POLICY): void
    {
        $policy = $status === null ? explode('  require_use:', $policy)[0] : $policy . $reserve;
        file_put_contents("$this->root/qmx.yaml", $policy . "\n");
        $process = new Process([
            \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--strict-policy', '--format=json',
            '--no-progress', '--workers=0', '--no-cache', '--fail-on=none',
        ], $this->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        $statuses = [];
        $omissions = [];
        $reasons = [];
        foreach ($report['policy']['obligations'] as $item) {
            foreach ($item['evidence'] ?? [] as $entry) {
                if (($entry['category'] ?? null) === 'directions') {
                    $statuses[] = $entry['status'];
                    $omissions = $entry['omissions'];
                    $reasons = $item['reasons'];
                }
            }
        }
        self::assertSame([$exit, $status === null ? [] : [$status]], [$process->getExitCode(), $statuses], $process->getErrorOutput());
        if ($reason !== null) {
            self::assertStringContainsString($reason, implode(' ', $omissions));
            self::assertStringContainsString($reason, implode(' ', $reasons));
        }
    }
}
