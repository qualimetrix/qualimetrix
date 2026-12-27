<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions;
use Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(BaselineUpdateCommand::class)]
#[CoversClass(BaselineUpdater::class)]
final class BaselineRecordExclusionsTest extends TestCase
{
    private string $root;
    private string $cwd;
    private string $path;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->root = TempDirectory::create('qmx-record-exclusions-');
        $this->path = $this->root . '/baseline.json';
        mkdir($this->root . '/src/Domain', 0777, true);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->root . '/src/Foo.php', '<?php namespace App; class Foo { public function bar(): object { return new \\App\\Domain\\Bar(); } }');
        file_put_contents($this->root . '/src/Domain/Bar.php', '<?php namespace App\\Domain; class Bar {}');
        file_put_contents($this->root . '/src/Extra.php', '<?php namespace App; class Extra {}');
        chdir($this->root);
        $this->configuration(false);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itRecordsTheDefinitionAndMakesTheAffectedAggregateComparable(): void
    {
        file_put_contents($this->root . '/src/Peer.php', '<?php namespace App; class Peer {}');
        file_put_contents($this->root . '/src/Other.php', '<?php namespace App; class Other {}');
        $selection = ['--only-rule' => ['size.class-count'], '--rule-opt' => ['size.class-count:warning=2', 'size.class-count:error=100']];
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], ...$selection]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay() . $generated->getErrorOutput());
        $payload = $this->payload();
        self::assertSame(['ns:App'], array_keys($payload['entries']));
        self::assertSame([4], $payload['entries']['ns:App'][0]['magnitudes']);
        foreach ($payload['entries'] as &$entries) {
            foreach ($entries as &$entry) {
                $entry['mode'] = 'suppress';
            }
            unset($entry);
        }
        unset($entries);
        file_put_contents($this->path, json_encode($payload, \JSON_THROW_ON_ERROR));
        $before = (string) file_get_contents($this->path);
        $this->configuration(true);

        $ordinary = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], ...$selection]);
        self::assertSame(0, $ordinary->getStatusCode(), $ordinary->getDisplay() . $ordinary->getErrorOutput());
        self::assertStringContainsString('exclusions-differ', $ordinary->getDisplay());
        self::assertSame($before, file_get_contents($this->path));

        $record = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--record-exclusions' => true, ...$selection]);
        self::assertSame(0, $record->getStatusCode(), $record->getDisplay() . $record->getErrorOutput());
        self::assertStringContainsString('re-recorded', $record->getDisplay());
        self::assertStringContainsString('exclusions changed: 4 -> 3', $record->getDisplay());
        $after = $this->payload();
        self::assertSame([3], $after['entries']['ns:App'][0]['magnitudes']);
        self::assertSame(['patterns' => ['exact:src/Extra.php'], 'generated' => 'excluded'], $after['exclusions']);
        self::assertSame($payload['scope'], $after['scope']);
        foreach ($after['entries'] as $entries) {
            foreach ($entries as $entry) {
                self::assertSame('suppress', $entry['mode']);
            }
        }
        $check = $this->execute(CheckCommand::class, ['paths' => ['src'], '--baseline' => $this->path, ...$selection, '--format' => 'json']);
        self::assertSame(0, $check->getStatusCode(), $check->getDisplay() . $check->getErrorOutput());
        self::assertStringNotContainsString('exclusions-differ', $check->getDisplay());
    }

    #[Test]
    public function itKeepsSourceOwnedLayerOccurrencesComparableWhenAnUnrelatedFileIsExcluded(): void
    {
        $selection = ['--only-rule' => ['architecture.layer-violation']];
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], ...$selection]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay() . $generated->getErrorOutput());
        self::assertSame(1, array_sum(array_map('count', $this->payload()['entries'])));
        $before = (string) file_get_contents($this->path);
        $this->configuration(true);

        $unaccepted = $this->execute(CheckCommand::class, ['paths' => ['src'], ...$selection, '--format' => 'json']);
        $findings = json_decode($unaccepted->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertCount(1, $findings['violations']);
        $accepted = $this->execute(CheckCommand::class, ['paths' => ['src'], '--baseline' => $this->path, ...$selection, '--format' => 'json', '--fail-on' => 'warning']);
        self::assertSame(0, $accepted->getStatusCode(), $accepted->getErrorOutput());
        $findings = json_decode($accepted->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], $findings['violations']);
        $ordinary = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], ...$selection]);
        self::assertSame(0, $ordinary->getStatusCode(), $ordinary->getDisplay() . $ordinary->getErrorOutput());
        self::assertStringContainsString('1 unchanged', $ordinary->getDisplay());
        self::assertStringNotContainsString('exclusions-differ', $ordinary->getDisplay());
        self::assertSame($before, file_get_contents($this->path));
    }

    #[Test]
    public function itOffersAndRemovesADeclarationWhoseOwnSourceWasExcluded(): void
    {
        file_put_contents($this->root . '/src/Foo.php', '<?php namespace App; class Foo { public function run($a) { '
            . str_repeat('if ($a) { echo 1; } ', 20) . '} }');
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['complexity.ccn']]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay());
        self::assertCount(1, $this->payload()['entries']);
        $before = (string) file_get_contents($this->path);
        $config = (string) file_get_contents($this->root . '/qmx.yaml');
        file_put_contents($this->root . '/qmx.yaml', "exclude: [{exact: 'src/Foo.php'}]\n" . $config);
        $cleanup = $this->execute(BaselineCleanupCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['complexity.ccn']]);
        self::assertSame(0, $cleanup->getStatusCode(), $cleanup->getDisplay());
        self::assertStringContainsString('declaration:callable:App\\Foo::run@src/Foo.php', $cleanup->getDisplay());
        self::assertStringContainsString('newly excluded', $cleanup->getDisplay());
        self::assertSame($before, file_get_contents($this->path));
        $record = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--record-exclusions' => true, '--only-rule' => ['complexity.ccn']]);
        self::assertSame(0, $record->getStatusCode(), $record->getDisplay() . $record->getErrorOutput());
        self::assertStringContainsString('exclusions-removed-population', $record->getDisplay());
        self::assertSame([], $this->payload()['entries']);
    }

    #[Test]
    public function itRemovesARecordedGroupThatTheNewExclusionProvesGone(): void
    {
        file_put_contents($this->root . '/src/Foo.php', '<?php goto done; done: echo 1;');
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['code-smell.goto']]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay() . $generated->getErrorOutput());
        self::assertNotEmpty($this->payload()['entries']);
        $config = (string) file_get_contents($this->root . '/qmx.yaml');
        file_put_contents($this->root . '/qmx.yaml', "exclude: [{exact: 'src/Foo.php'}]\n" . $config);

        $record = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--record-exclusions' => true, '--only-rule' => ['code-smell.goto']]);

        self::assertSame(0, $record->getStatusCode(), $record->getDisplay() . $record->getErrorOutput());
        self::assertStringContainsString('exclusions-removed-population', $record->getDisplay());
        self::assertSame([], $this->payload()['entries']);
        self::assertSame(['exact:src/Foo.php'], $this->payload()['exclusions']['patterns']);
    }

    #[Test]
    public function itNamesTheNewlyExcludedFileWhenCleanupOffersItsEntry(): void
    {
        file_put_contents($this->root . '/src/Foo.php', '<?php goto done; done: echo 1;');
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['code-smell.goto']]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay() . $generated->getErrorOutput());
        self::assertNotEmpty($this->payload()['entries']);
        $before = (string) file_get_contents($this->path);
        $config = (string) file_get_contents($this->root . '/qmx.yaml');
        file_put_contents($this->root . '/qmx.yaml', "exclude: [{exact: 'src/Foo.php'}]\n" . $config);

        $cleanup = $this->execute(BaselineCleanupCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['code-smell.goto']]);

        self::assertSame(0, $cleanup->getStatusCode(), $cleanup->getDisplay() . $cleanup->getErrorOutput());
        self::assertStringContainsString('file:src/Foo.php', $cleanup->getDisplay());
        self::assertStringContainsString('this identity belongs to a file newly excluded from analysis', $cleanup->getDisplay());
        self::assertStringNotContainsString('stale: nothing reported for this identity', $cleanup->getDisplay());
        self::assertSame($before, file_get_contents($this->path));
    }

    #[Test]
    public function itReportsNamedEntryOutcomesBeforeRefusingAnUnavailableRecapture(): void
    {
        file_put_contents($this->root . '/src/Foo.php', '<?php goto done; done: echo 1;');
        file_put_contents($this->root . '/src/Extra.php', '<?php goto done; done: echo 1;');
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['code-smell.goto']]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay() . $generated->getErrorOutput());
        self::assertSame(2, array_sum(array_map('count', $this->payload()['entries'])));
        $before = (string) file_get_contents($this->path);
        file_put_contents($this->root . '/src/Foo.php', '<?php echo 1;');
        $this->configuration(true);

        $record = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--record-exclusions' => true, '--only-rule' => ['code-smell.goto']]);

        self::assertSame(3, $record->getStatusCode(), $record->getDisplay() . $record->getErrorOutput());
        self::assertSame($before, file_get_contents($this->path));
        self::assertStringContainsString('an exclusion-affected group', $record->getDisplay() . $record->getErrorOutput());
        self::assertStringContainsString('file:src/Foo.php', $record->getDisplay(), 'Unavailable entry must be named before write refusal.');
        self::assertStringContainsString('file:src/Extra.php', $record->getDisplay(), 'Excluded entry must be named before write refusal.');
        self::assertStringContainsString('refused', $record->getDisplay());
        self::assertStringContainsString('removed', $record->getDisplay());
    }

    #[Test]
    public function itRemovesAnExcludedArchitectureSourceWithExactDeclarationProvenance(): void
    {
        $generated = $this->execute(BaselineGenerateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--only-rule' => ['architecture.layer-violation']]);
        self::assertSame(0, $generated->getStatusCode(), $generated->getDisplay() . $generated->getErrorOutput());
        self::assertSame(1, array_sum(array_map('count', $this->payload()['entries'])));
        $config = (string) file_get_contents($this->root . '/qmx.yaml');
        file_put_contents($this->root . '/qmx.yaml', "exclude: [{exact: 'src/Foo.php'}]\n" . $config);

        $record = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src'], '--record-exclusions' => true, '--only-rule' => ['architecture.layer-violation']]);

        self::assertSame(0, $record->getStatusCode(), $record->getDisplay() . $record->getErrorOutput());
        self::assertSame([], $this->payload()['entries']);
        self::assertStringContainsString('exclusions-removed-population', $record->getDisplay());
    }

    #[Test]
    public function itRefusesDifferentPathsEvenUnderForceWithoutWriting(): void
    {
        (new BaselineWriter())->write(new Baseline((new FixedClock())->now(), ['src'], [], new RecordedExclusions([], GeneratedFilePolicy::Exclude)), TargetPath::resolve($this->path), AbsolutePath::fromString($this->root));
        unlink($this->path . '.lock');
        $before = (string) file_get_contents($this->path);
        foreach ([false, true] as $force) {
            $tester = $this->execute(BaselineUpdateCommand::class, ['baseline' => $this->path, 'paths' => ['src/Foo.php'], '--record-exclusions' => true, '--force' => $force]);
            self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
            self::assertStringContainsString('exactly the recorded paths', $tester->getDisplay() . $tester->getErrorOutput());
            self::assertSame($before, file_get_contents($this->path));
            self::assertFileDoesNotExist($this->path . '.lock');
        }
    }

    private function configuration(bool $exclude): void
    {
        file_put_contents($this->root . '/qmx.yaml', ($exclude ? "exclude: [{exact: 'src/Extra.php'}]\n" : '') . <<<'YAML'
            architecture:
              layers:
                - name: app
                  patterns: ['App\Foo', 'App\Extra']
                - name: domain
                  patterns: ['App\Domain\**']
              allow:
                app: []
                domain: []
              coverage: ignore
            YAML);
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     */
    private function execute(string $class, array $input): CommandTester
    {
        $command = (new ContainerFactory())->create()->get($class);
        \assert($command instanceof Command);
        $tester = new CommandTester($command);
        $tester->execute([...$input, '--no-progress' => true], ['capture_stderr_separately' => true]);
        return $tester;
    }

    /** @return array{entries: array<string, list<array<string, mixed>>>, scope: list<string>, exclusions: array<string, mixed>} */
    private function payload(): array
    {
        return json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
    }
}
