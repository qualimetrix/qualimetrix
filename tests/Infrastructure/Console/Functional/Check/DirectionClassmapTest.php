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
    public function itStillRecognizesClosedPopulationsAndVerifiedSites(): void
    {
        mkdir("$this->root/src/node_modules");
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

    private function check(string $reserve, int $exit, ?string $status): void
    {
        $policy = $status === null ? explode('  require_use:', self::POLICY)[0] : self::POLICY . $reserve;
        file_put_contents("$this->root/qmx.yaml", $policy . "\n");
        $process = new Process([
            \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--strict-policy', '--format=json',
            '--no-progress', '--workers=0', '--no-cache', '--fail-on=none',
        ], $this->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        $statuses = [];
        foreach ($report['policy']['obligations'] as $item) {
            foreach ($item['evidence'] ?? [] as $entry) {
                if (($entry['category'] ?? null) === 'directions') {
                    $statuses[] = $entry['status'];
                }
            }
        }
        self::assertSame([$exit, $status === null ? [] : [$status]], [$process->getExitCode(), $statuses], $process->getErrorOutput());
    }
}
