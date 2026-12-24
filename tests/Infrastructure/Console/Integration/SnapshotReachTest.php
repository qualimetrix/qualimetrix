<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryArguments;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotConsumersCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotUnreachedCommand;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(QuestionCommand::class)]
#[CoversClass(QueryArguments::class)]
#[CoversClass(SnapshotConsumersCommand::class)]
#[CoversClass(SnapshotUnreachedCommand::class)]
final class SnapshotReachTest extends TestCase
{
    private string $root;
    private string $project;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-reach-' . bin2hex(random_bytes(12));
        $this->project = $this->root . '/project';
        mkdir($this->project . '/src', 0o700, true);
        file_put_contents($this->project . '/composer.json', '{}');
        file_put_contents($this->project . '/qmx.yaml', <<<'YAML'
            paths: [src]
            architecture:
              entry_points: [{suffix: Controller}]
              views:
                roles:
                  layers:
                    - {name: web, suffix: Controller}
            YAML);
        file_put_contents($this->project . '/src/A.php', <<<'PHP'
            <?php
            namespace App;
            class AController {
                function listAll() { new Reader; new SearchResult; }
                function search() { new SearchResult; new DetailResult; }
            }
            class BController { function run() { new Reader; } }
            class Reader { function parse() { new Token; new \Vendor\ExternalType; } }
            class Token { function issue() { new Reader; } }
            class SearchResult {}
            class DetailResult {}
            class PreviewFilter {}
            class UnusedFilter {}
            PHP);
        file_put_contents($this->project . '/src/B.php', '<?php namespace App; class PreviewFilter {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itUsesTheSameStaticWitnessesAndDeclarationRosterOffline(): void
    {
        $live = $this->json(0, 'consumers', 'reader', '--workers=0');
        self::assertSame('refreshed', $live['status']);
        self::assertSame(['App\AController', 'App\BController'], array_column($live['items'], 'name'));
        self::assertSame([], $this->json(0, 'consumers', 'Token', '--no-refresh')['items']);
        $token = $this->json(0, 'consumers', 'Token', '--transitive', '--limit=1');
        self::assertSame(1, $token['omitted']);
        self::assertSame(['App\Reader', 'App\Token'], array_column($token['items'][0]['steps'], 'to'));
        $unreached = $this->json(0, 'unreached', '--view=roles', '--verify');
        self::assertSame(['App\PreviewFilter', 'App\UnusedFilter'], array_column($unreached['items'], 'name'));
        self::assertSame([12, 1], array_column($unreached['items'][0]['sites'], 'line'));
        self::assertSame([null], $unreached['items'][0]['groups']);
        $fixed = '--snapshot=' . $live['id'];
        (new Filesystem())->remove([$this->project . '/src', $this->project . '/composer.json', $this->project . '/qmx.yaml']);
        self::assertSame($live['items'], $this->json(0, 'consumers', 'Reader', $fixed)['items']);
        self::assertSame($unreached['items'], $this->json(0, 'unreached', '--view=roles', $fixed)['items']);
        $one = $this->json(0, 'unreached', '--limit=1', $fixed);
        self::assertSame(1, $one['omitted']);
        self::assertSame(2, $one['omittedSites']);
        self::assertCount(1, $one['items'][0]['sites']);
        $all = $this->json(0, 'consumers', 'Reader', '--by=view:roles', '--transitive', $fixed);
        self::assertSame([['web'], ['web'], [null]], array_column($all['items'], 'groups'));
        foreach (['SearchResult' => 4, 'DetailResult' => 5] as $dto => $line) {
            $rows = $this->json(0, 'consumers', $dto, $fixed)['items'];
            self::assertSame(['App\AController'], array_column($rows, 'name'));
            self::assertSame([$line], array_column($rows[0]['steps'], 'line'));
        }
        $external = $this->json(0, 'consumers', 'ExternalType', '--by=class', $fixed);
        self::assertSame(['App\Reader'], array_column($external['items'], 'name'));
        $this->json(3, 'consumers', 'Reader', '--by=view:ROLES', $fixed);
        $this->json(3, 'unreached', 'src', $fixed);
        $this->json(3, 'unreached', '--verify', $fixed);
        $text = $this->cli('consumers', 'Token', $fixed, '--quiet');
        self::assertSame(0, $text['exitCode']);
        self::assertStringContainsString('out-of-scope tests', $text['stdout']);
        self::assertStringContainsString('Uncertain declarations: 0. View: roles.', $this->cli('unreached', '--view=roles', $fixed)['stdout']);
    }

    #[Test]
    public function itContinuesFromADemandedPortToItsImplementations(): void
    {
        file_put_contents($this->project . '/src/Port.php', <<<'PHP'
            <?php
            namespace App;
            interface Port {}
            abstract class Base implements Port {}
            /** @extends Base */
            final class Adapter extends Base {
                function run() { new Client; }
            }
            class Client {}
            class PayController extends SharedParent { function pay(Port $port) {} }
            class UnroutedPage extends SharedParent {}
            abstract class SharedParent {}
            PHP);
        $unreached = $this->json(0, 'unreached', '--workers=0');
        self::assertSame(
            ['App\PreviewFilter', 'App\UnroutedPage', 'App\UnusedFilter'],
            array_column($unreached['items'], 'name'),
        );
        self::assertStringContainsString('wired or not', $unreached['limitations']);
        $fixed = '--snapshot=' . $unreached['id'];
        $client = $this->json(0, 'consumers', 'Client', '--transitive', $fixed);
        self::assertSame(['App\PayController'], array_column($client['items'], 'name'));
        self::assertSame([
            ['from' => 'App\PayController', 'to' => 'App\Port', 'file' => 'src/Port.php', 'line' => 10, 'kind' => 'type_hint'],
            ['from' => 'App\Port', 'to' => 'App\Base', 'file' => 'src/Port.php', 'line' => 4, 'kind' => 'implementation'],
            ['from' => 'App\Base', 'to' => 'App\Adapter', 'file' => 'src/Port.php', 'line' => 6, 'kind' => 'implementation'],
            ['from' => 'App\Adapter', 'to' => 'App\Client', 'file' => 'src/Port.php', 'line' => 7, 'kind' => 'new'],
        ], $client['items'][0]['steps']);
        $classes = $this->json(0, 'consumers', 'Adapter', '--by=class', '--transitive', $fixed);
        self::assertSame(['App\PayController'], array_column($classes['items'], 'name'));
        self::assertSame([], $this->json(0, 'consumers', 'Adapter', '--by=class', $fixed)['items']);
        self::assertSame([], $this->json(0, 'path', 'PayController', 'Adapter', $fixed)['items']);
        self::assertStringContainsString(<<<'TEXT'

            App\PayController  4 steps
              App\PayController -> App\Port  src/Port.php:10 type_hint
              App\Port -> App\Base  src/Port.php:4 implementation
              App\Base -> App\Adapter  src/Port.php:6 implementation
              App\Adapter -> App\Client  src/Port.php:7 new

            TEXT, $this->cli('consumers', 'Client', '--transitive', $fixed)['stdout']);
    }

    #[Test]
    public function itAppliesWorkOverridesOnlyToTheQuestion(): void
    {
        $failure = $this->json(3, 'consumers', 'Reader', '--workers=0', '--max-reach-work=1');
        self::assertArrayNotHasKey('items', $failure);
        self::assertSame('fresh', $this->json(0, 'consumers', 'Reader', '--no-refresh')['status']);
        file_put_contents($this->project . '/qmx.yaml', "\n  max_reach_work: 1\n", \FILE_APPEND);
        $override = '--max-reach-work=1000';
        $live = $this->json(0, 'consumers', 'Reader', '--workers=0', $override);
        foreach (['--no-refresh', '--snapshot=' . $live['id']] as $selection) {
            $failure = $this->json(3, 'consumers', 'Reader', $selection);
            self::assertArrayNotHasKey('items', $failure);
            self::assertStringContainsString('--max-reach-work', json_encode($failure, \JSON_THROW_ON_ERROR));
            self::assertSame($live['items'], $this->json(0, 'consumers', 'Reader', $selection, $override)['items']);
            $this->json(3, 'unreached', $selection);
            $this->json(0, 'unreached', $selection, $override);
        }
    }

    #[Test]
    public function itAccountsForTestsOnlyWithinTheSelectedScope(): void
    {
        mkdir($this->project . '/tests');
        file_put_contents($this->project . '/tests/TestController.php', <<<'PHP'
            <?php namespace App;
            class TestController { function preview() { new PreviewFilter; } }
            PHP);
        $source = $this->json(0, 'unreached', '--workers=0');
        self::assertSame(['App\PreviewFilter', 'App\UnusedFilter'], array_column($source['items'], 'name'));
        self::assertStringContainsString('out-of-scope tests', $source['limitations']);
        $both = $this->json(0, 'unreached', 'src', 'tests', '--workers=0');
        self::assertSame(['App\UnusedFilter'], array_column($both['items'], 'name'));
    }

    #[Test]
    public function itRefusesMalformedOptionsBeforeRefreshAndRequiresCriteriaOnlyForEntryQuestions(): void
    {
        $this->json(3, 'consumers', 'Token', '--by=view:');
        $this->json(3, 'consumers', 'Token', '--by=namespace:1');
        $this->json(3, 'unreached', '--view=');
        $this->json(3, 'unreached', '--max-reach-work=0');
        $this->json(3, 'consumers', 'Token', '--max-reach-work=999999999999999999999');
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
        file_put_contents($this->project . '/qmx.yaml', 'paths: [src]');
        $live = $this->json(0, 'consumers', 'Token', '--by=class', '--workers=0');
        $fixed = '--snapshot=' . $live['id'];
        $this->json(3, 'unreached', $fixed);
        $this->json(3, 'consumers', 'Reader', $fixed);
        $this->json(0, 'consumers', 'Reader', '--by=class', $fixed);
    }

    #[Test]
    public function itWithholdsTheComplementWhenRootsOrCollectionAreMissing(): void
    {
        file_put_contents($this->project . '/qmx.yaml', "paths: [src]\narchitecture:\n  entry_points: [{suffix: Command}]");
        $empty = $this->json(0, 'unreached', '--workers=0');
        self::assertTrue($empty['complete']);
        self::assertTrue($empty['gap']);
        self::assertSame([], $empty['items']);
        self::assertTrue($this->json(0, 'consumers', 'Reader', '--snapshot=' . $empty['id'])['gap']);
        file_put_contents($this->project . '/src/C.php', '<?php class RootCommand {}');
        file_put_contents($this->project . '/src/Broken.php', '<?php class Broken {');
        $partial = $this->json(0, 'unreached', '--workers=0');
        self::assertFalse($partial['complete']);
        self::assertTrue($partial['gap']);
        self::assertSame([], $partial['items']);
        self::assertSame([], $this->json(0, 'unreached', '--snapshot=' . $partial['id'])['items']);
    }

    /** @return array<string,mixed> */
    private function json(int $exit, string ...$arguments): array
    {
        $run = $this->cli(...[...$arguments, '--format=json']);
        self::assertSame($exit, $run['exitCode'], $run['stdout'] . $run['stderr']);

        return json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{exitCode:int,stdout:string,stderr:string} */
    private function cli(string $question, string ...$arguments): array
    {
        return ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:graph:' . $question, ...array_values($arguments), '--cache-dir=../cache',
        ], $this->project);
    }
}
