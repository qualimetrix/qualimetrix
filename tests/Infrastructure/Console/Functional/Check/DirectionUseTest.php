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
final class DirectionUseTest extends TestCase
{
    private const string CONFIG = <<<'YAML'
        architecture:
          layers:
            - {name: client, patterns: ['App\Client\**']}
            - {name: api, patterns: ['App\Api\**']}
          allow: {client: [api]}
          required_roots: {src/Client: [client]}
          require_use:
            directions: [{from: client, to: api, roots: [src/Client]}]
        YAML;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-directions-' . bin2hex(random_bytes(6));
        mkdir("$this->root/src/Client", 0o700, true);
        mkdir("$this->root/src/Api", 0o700);
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents("$this->root/src/Api/Gateway.php", '<?php namespace App\Api; class Gateway {} class Result {}');
        $this->configure(self::CONFIG);
        $this->client('');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itJudgesThePermissionOnceUntilItsLastEligibleReaderDisappears(): void
    {
        $this->client('public Gateway $gateway; public Result $result;');
        $first = $this->answer(0, '--strict-policy');
        self::assertSame('witnessed', $first['status']);
        self::assertSame('App\Api\Gateway', $first['site']['target']);
        self::assertSame('property_type', $first['site']['kind']);
        $this->client('public Result $result;');
        self::assertSame('App\Api\Result', $this->answer(0, '--only-rule=architecture.direction-use')['site']['target']);
        $this->client('');
        self::assertSame('unused', $this->answer(2, '--strict-policy')['status']);
        self::assertSame('unused', $this->answer(2)['status']);
    }

    #[Test]
    public function itRejectsAUsedReserveAndDoesNotExemptAnOpenPopulation(): void
    {
        $this->configure(self::CONFIG . "\n    reserves: [{category: directions, from: client, to: api, reason: 'Release window'}]");
        self::assertSame('exempt', $this->answer(0, '--strict-policy')['status']);
        $this->client('public Gateway $gateway;');
        $used = $this->answer(2, '--strict-policy');
        self::assertSame('witnessed', $used['status']);
        self::assertSame('Release window', $used['reserve']);
        $this->client('');
        unlink("$this->root/src/Api/Gateway.php");
        self::assertSame('unknown', $this->answer(4, '--strict-policy')['status']);
    }

    #[Test]
    public function itOnlyCreditsTheExactGrantForAnAdmittedRelation(): void
    {
        $this->client('/** @param list<Gateway> $items */ public function load(array $items): void {}');
        $this->configure(str_replace('[api]', '[{target: api, relations: [docblock]}]', self::CONFIG));
        self::assertSame('docblock', $this->answer(0, '--strict-policy')['site']['kind']);
        $this->configure(str_replace('[api]', '[{target: api, relations: [type_reference]}]', self::CONFIG));
        self::assertSame('unused', $this->answer(2, '--strict-policy')['status']);
    }

    #[Test]
    public function itKeepsTheWitnessWhenTheSameSiteAlsoViolatesVisibility(): void
    {
        $this->client('public Gateway $gateway;');
        $this->configure(str_replace('name: api,', 'name: api, exposes: [],', self::CONFIG));
        self::assertSame('witnessed', $this->answer(0, '--strict-policy')['status']);
    }

    #[Test]
    public function itWillNotCertifyUseOfAThirdPartyLayerByNameAlone(): void
    {
        $this->configure(str_replace('App\Api\**', 'External\**', self::CONFIG));
        $this->client('public \External\Gateway $service;');
        self::assertSame('unknown', $this->answer(4, '--strict-policy')['status']);
    }

    #[Test]
    public function itWithholdsAnAbsenceWhenAnOmittedClassCouldChangeReferenceSpelling(): void
    {
        $this->client('public \App\API\Target $target;');
        $this->configure(self::CONFIG . "\nexclude: [{exact: src/Api/Target.php}]");
        file_put_contents("$this->root/src/Api/Target.php", '<?php namespace App\Api; final class Target {}');
        self::assertSame('unknown', $this->answer(4, '--strict-policy')['status']);
        $this->configure(self::CONFIG);
        self::assertSame('witnessed', $this->answer(0, '--strict-policy')['status']);
    }

    #[Test]
    public function itRequiresAnInvariantOwnerWhenDevelopmentCodeCouldChangeTheSpelling(): void
    {
        mkdir("$this->root/dev", 0o700);
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"App\\\\":"src/"}},"autoload-dev":{"classmap":["dev/"]}}');
        $this->client('public Gateway $gateway;');
        $reserve = "\n    reserves: [{category: directions, from: client, to: api, reason: 'Release window'}]";
        $this->configure(self::CONFIG . $reserve);
        self::assertSame('unknown', $this->answer(4, '--strict-policy')['status']);
        // A missing declaration can change case but cannot change segment lengths.
        $invariant = str_replace(['App\Client\**', 'App\Api\**'], ['*\??????\**', '*\???\**'], self::CONFIG);
        $this->configure($invariant . $reserve);
        self::assertSame('witnessed', $this->answer(2, '--strict-policy')['status']);
    }

    #[Test]
    public function itKeepsAProvenSiteBesideAnIndependentMissingDirectory(): void
    {
        $this->client('public Gateway $gateway;');
        $this->configure(str_replace('src/Client: [client]', 'src/Client: [client], absent: [api]', self::CONFIG));
        self::assertSame('witnessed', $this->answer(2, '--strict-policy')['status']);
    }

    #[Test]
    public function itCannotDeclareAnInstanceMissingWhenAConflictingHeaderCanRestoreIt(): void
    {
        file_put_contents("$this->root/src/Marker.php", '<?php interface Marker {}');
        file_put_contents("$this->root/src/First.php", '<?php namespace App\Payments; class Service implements \Marker {}');
        file_put_contents("$this->root/src/Second.php", '<?php namespace App\Payments; class Service {}');
        $this->configure(<<<'YAML'
            architecture:
              layers:
                - {name: client, patterns: ['App\Client\**']}
                - {name: 'api-{area}', patterns: ['App\{area}\**'], exclude: {implements: ['\Marker']}}
              allow: {client: [api-Payments]}
              required_roots: {src/Client: [client]}
              require_use:
                directions: [{from: client, to: api-Payments, roots: [src/Client]}]
            YAML);
        self::assertSame('unknown', $this->answer(4, '--strict-policy')['status']);
        unlink("$this->root/src/Second.php");
        self::assertSame('stale-reference', $this->answer(2, '--strict-policy')['status']);
    }

    #[Test]
    public function itDistinguishesAReserveFromAMissingTemplateInstance(): void
    {
        $this->configure(<<<'YAML'
            architecture:
              layers:
                - {name: client, patterns: ['App\Client\**']}
                - {name: 'api-{area}', patterns: ['App\{area}\**']}
              allow: {client: [api-Payments]}
              required_roots: {src/Client: [client]}
              require_use:
                directions: [{from: client, to: api-Payments, roots: [src/Client]}]
                reserves: [{category: directions, from: client, to: api-Payments, reason: 'Release window'}]
            YAML);
        self::assertSame('stale-reference', $this->answer(2, '--strict-policy')['status']);
        foreach (['One', 'Two'] as $name) {
            file_put_contents("$this->root/src/$name.php", '<?php namespace App\Other; final class Shared {}');
        }
        self::assertSame('stale-reference', $this->answer(2, '--strict-policy')['status']);
    }

    #[Test]
    #[TestWith(['{"psr-4":{"App\\\\Client\\\\":"dev/"}}'])]
    #[TestWith(['{"classmap":["dev/"]}'])]
    #[TestWith(['{"files":["dev/Only.php"]}'])]
    public function itNeverProvesAbsenceByExcludingTheOnlyDevelopmentCaller(string $development): void
    {
        mkdir("$this->root/dev", 0o700);
        file_put_contents("$this->root/dev/Only.php", '<?php namespace App\Client; class Only {public \App\Api\Gateway $service;}');
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"App\\\\":"src/"}},"autoload-dev":' . $development . '}');
        self::assertSame('unknown', $this->answer(4, '--strict-policy')['status']);
        self::assertSame('unknown', $this->answer(0)['status']);
        $this->configure("include_autoload_dev: true\n" . self::CONFIG);
        self::assertSame('dev/Only.php', $this->answer(0, '--strict-policy')['site']['file']);
    }

    private function configure(string $policy): void
    {
        file_put_contents("$this->root/qmx.yaml", $policy . "\n");
    }

    private function client(string $body): void
    {
        file_put_contents("$this->root/src/Client/Reader.php", '<?php namespace App\Client; use App\Api\{Gateway, Result}; class Reader {' . $body . '}');
    }

    /** @return array<string, mixed> */
    private function answer(int $exit, string ...$arguments): array
    {
        $process = new Process([
            \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--format=json', '--fail-on=none',
            '--no-cache', '--no-progress', '--workers=0', ...$arguments,
        ], $this->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $answers = [];
        foreach ($report['policy']['obligations'] as $item) {
            foreach ($item['evidence'] ?? [] as $entry) {
                if (($entry['category'] ?? null) === 'directions') {
                    $answers[] = $entry;
                }
            }
        }
        self::assertCount(1, $answers, $process->getOutput());
        return $answers[0];
    }
}
