<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(CheckCommand::class)]
final class SkippedDirectionTest extends TestCase
{
    private const string IMPORTS = "imports: [grant.yaml, selection.yaml, reserve.yaml]\n";
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-skip-' . bin2hex(random_bytes(6));
        mkdir("$this->root/src/Client", 0o700, true);
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents("$this->root/src/Client/Reader.php", '<?php namespace App\Client; class Reader {}');
        file_put_contents("$this->root/src/Gateway.php", '<?php namespace App; class Gateway {}');
        file_put_contents("$this->root/grant.yaml", <<<'YAML'
            architecture:
              layers:
                - {name: client, patterns: ['App\Client\**']}
                - {name: api, patterns: ['App\Gateway']}
              allow: {client: [{target: api, relations: [new]}]}
              required_roots: {src/Client: [client]}
            YAML);
        file_put_contents("$this->root/selection.yaml", "architecture:\n  require_use:\n    directions: [{from: client, to: api, roots: [src/Client]}]\n");
        file_put_contents("$this->root/reserve.yaml", "architecture:\n  require_use:\n    reserves: [{category: directions, from: client, to: api, reason: 'Release window'}]\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itKeepsTheImportedDeclarationWhenDisabledByTheProjectOrInvocation(): void
    {
        file_put_contents("$this->root/qmx.yaml", self::IMPORTS);
        $live = $this->policy();
        $selected = $live['obligations'][0];
        self::assertSame('exempt', $selected['evidence'][0]['status']);
        self::assertArrayNotHasKey('declaration', $selected);
        $filtered = $this->policy('--disable-rule=architecture.direction-use');
        file_put_contents("$this->root/qmx.yaml", self::IMPORTS . "rules: {architecture.direction-use: false}\n");
        $disabled = $this->policy();
        foreach ([$filtered, $disabled] as $policy) {
            self::assertSame([2, 1, 1, 0], [$policy['required'], $policy['evaluated'], $policy['skipped'], $policy['unjudged']]);
            $item = $policy['obligations'][0];
            self::assertSame($selected['key'], $item['key']);
            self::assertSame($selected['label'], $item['label']);
            self::assertSame('skipped', $item['state']);
            self::assertFalse($item['local']);
            self::assertSame([], $item['breaches']);
            self::assertArrayNotHasKey('evidence', $item);
            self::assertSame([
                'category' => 'directions', 'view' => 'default', 'from' => 'client', 'to' => 'api',
                'roots' => ['src/Client'], 'relations' => ['new'],
                'source' => 'selection.yaml architecture.require_use.directions[0]',
                'grantSource' => 'grant.yaml architecture.allow.client[0]',
                'reserveSource' => 'reserve.yaml architecture.require_use.reserves[0]', 'reserve' => 'Release window',
            ], $item['declaration']);
        }
        self::assertStringContainsString('--disable-rule', $filtered['obligations'][0]['reasons'][0]);
        self::assertStringContainsString('rules.architecture.direction-use: false', $disabled['obligations'][0]['reasons'][0]);
        $text = $this->check('text');
        foreach (['skipped: rules.architecture.direction-use: false', 'declaration: view: default', 'roots: src/Client',
            'source: selection.yaml', 'grant source: grant.yaml', 'reserve: Release window', 'reserve source: reserve.yaml'] as $detail) {
            self::assertStringContainsString($detail, $text);
        }
        self::assertStringNotContainsString('evidence:', $text);
        $refusal = json_decode($this->check('json', 3, '--strict-policy'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $refusal);
        self::assertStringContainsString($disabled['obligations'][0]['reasons'][0], $refusal['error']);
        self::assertArrayNotHasKey('policy', $refusal);
    }

    #[Test]
    public function itReportsALongImportChainOnceInTheProducerSelectionDetails(): void
    {
        $next = 'disabled.yaml';
        file_put_contents("$this->root/$next", "rules: {architecture.direction-use: false}\n");
        for ($i = 0; $i < 5; ++$i) {
            $file = "policy-import-number-$i.yaml";
            file_put_contents("$this->root/$file", "imports: [$next]\n");
            $next = $file;
        }
        $views = [];
        for ($i = 0; $i < 24; ++$i) {
            $views[] = "    view-$i:\n      layers: [{name: client, suffix: Reader}, {name: api, suffix: Gateway}]\n"
                . "      allow: {client: [api]}\n      required_roots: {src/Client: [client]}\n"
                . '      require_use: {directions: [{from: client, to: api, roots: [src/Client]}]}';
        }
        file_put_contents("$this->root/qmx.yaml", "imports: [$next]\narchitecture:\n  views:\n" . implode("\n", $views));
        $policy = $this->policy();
        self::assertSame(24, $policy['skipped']);
        self::assertCount(24, $policy['obligations']);
        foreach ($policy['obligations'] as $row) {
            self::assertStringContainsString('--format=suppressed', $row['reasons'][0]);
            self::assertLessThan(4096, \strlen(json_encode($row, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)));
            self::assertNull($row['declaration']['reserve']);
        }
        foreach (['text', 'summary', 'health'] as $format) {
            $body = $this->check($format);
            self::assertSame(24, substr_count($body, 'producer=architecture.direction-use'));
            self::assertSame(24, substr_count($body, 'declaration: view:'));
        }
        $report = json_decode($this->check('suppressed'), true, flags: \JSON_THROW_ON_ERROR);
        $producer = array_column($report['notRun'], null, 'producer')['architecture.direction-use'];
        self::assertSame('rules.architecture.direction-use: false', $producer['statement']);
        self::assertStringContainsString('disabled.yaml', $producer['layer']);
        self::assertStringContainsString($next, $producer['layer']);
        $cause = $producer['statement'] . ' (' . $producer['layer'] . ')';
        self::assertGreaterThan(256, \strlen($cause));

        $refusal = json_decode($this->check('json', 3, '--strict-policy'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('policy', $refusal);
        self::assertSame(1, substr_count($refusal['error'], $cause), $refusal['error']);
        self::assertStringNotContainsString('--format=suppressed', $refusal['error']);
        foreach ($policy['obligations'] as $row) {
            self::assertSame(1, substr_count($refusal['error'], $row['key']));
        }
    }

    /** @return array<string, mixed> */
    private function policy(string ...$options): array
    {
        $policy = json_decode($this->check('json', 0, ...$options), true, flags: \JSON_THROW_ON_ERROR)['policy'];
        foreach ($policy['obligations'] as $row) {
            if ($row['channel'] !== 'architecture.direction-use') {
                self::assertArrayNotHasKey('declaration', $row);
            }
        }
        $policy['obligations'] = array_values(array_filter($policy['obligations'], static fn(array $item): bool => $item['channel'] === 'architecture.direction-use'));
        return $policy;
    }

    private function check(string $format, int $exit = 0, string ...$options): string
    {
        $process = new Process([
            \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', "--format=$format",
            '--workers=0', '--no-progress', '--no-cache', ...$options,
        ], $this->root);
        $process->run();
        self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        return $process->getOutput();
    }
}
