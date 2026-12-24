<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Baseline\EntryBinding\UnusedEntryFinding;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateInvocation;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\StaleRemovalSummary;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** `baseline:update --remove-stale`: one run tightens the file and drops what `check` calls stale. */
#[CoversClass(BaselineUpdateCommand::class)]
#[CoversClass(BaselineUpdateInvocation::class)]
#[CoversClass(BaselineUpdater::class)]
#[CoversClass(StaleRemovalSummary::class)]
#[CoversClass(UnusedEntryFinding::class)]
final class BaselineRemoveStaleTest extends TestCase
{
    private const string RULES = <<<'YAML'
        paths: [src]
        cache: {enabled: false}
        parallel: {workers: 0}
        only_rules: [cohesion.lcom, code-smell.error-suppression, baseline.unused-entry]
        rules:
          cohesion.lcom: {warning: 2, error: 20, min_methods: 1}

        YAML;

    private string $root;
    private string $cwd;
    private ?ContainerBuilder $container = null;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->root = TempDirectory::create('qmx-ratchet-');
        mkdir($this->root . '/src');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 4));
        file_put_contents($this->root . '/src/Other.php', self::classOf('Other', 1));
        chdir($this->root);
        file_put_contents($this->root . '/qmx.yaml', self::RULES);
        $generated = $this->invoke(BaselineGenerateCommand::class, ['baseline' => 'baseline.json']);
        self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itRemovesAStaleEntryOnlyWhenAsked(): void
    {
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        $kept = (string) file_get_contents('baseline.json');
        $plain = $this->update();
        self::assertStringContainsString('1 skipped', $plain->getDisplay());
        self::assertSame($kept, file_get_contents('baseline.json'));

        $update = $this->update(['--remove-stale' => true]);
        self::assertSame(Command::SUCCESS, $update->getStatusCode(), $update->getDisplay());
        self::assertMatchesRegularExpression('/  removed  .+ cohesion\.lcom \[[0-9a-f]{12}\] \(stale\)/', $update->getDisplay());
        self::assertStringContainsString("cohesion.lcom: removed 1 of 1\n", $update->getDisplay());

        $settled = (string) file_get_contents('baseline.json');
        self::assertStringContainsString('No entry moved', $this->update(['--remove-stale' => true])->getDisplay());
        self::assertSame($settled, file_get_contents('baseline.json'));
    }

    /** `baseline:update` alone leaves a stale entry, so naming it as the cure sent the reader in a circle. */
    #[Test]
    public function itAdvisesAReviewAndTheCommandsThatRemoveAStaleEntry(): void
    {
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        $check = $this->invoke(CheckCommand::class, ['--baseline' => 'baseline.json', '--no-snapshot' => true, '--format' => 'json']);
        $violations = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['violations'];

        self::assertSame(['baseline.unused-entry'], array_column($violations, 'channel'));
        self::assertMatchesRegularExpression(
            '/^Check whether the code was fixed or a setting was loosened\. .+ baseline:cleanup .+ --remove=[0-9a-f]{12}; .+ baseline:update --remove-stale /',
            $violations[0]['recommendation'],
        );
    }

    #[Test]
    public function itTightensAndRemovesInTheSameRunAndKeepsWhatWasNotMeasured(): void
    {
        file_put_contents($this->root . '/src/Second.php', self::classOf('Second', 5));
        file_put_contents($this->root . '/src/smell.php', "<?php\n\$x = @file('x');\n");
        $this->invoke(BaselineGenerateCommand::class, ['baseline' => 'baseline.json', '--force' => true]);
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        file_put_contents($this->root . '/src/Second.php', self::classOf('Second', 3));
        file_put_contents($this->root . '/src/smell.php', "<?php\n\$x = file('x');\n");

        $update = $this->update(['--remove-stale' => true, '--only-rule' => ['cohesion.lcom']]);

        self::assertStringContainsString('1 updated, 0 unchanged, 1 removed, 1 not compared', $update->getDisplay());
        self::assertStringContainsString("cohesion.lcom: removed 1 of 2\n", $update->getDisplay());
        self::assertStringContainsString('code-smell.error-suppression', (string) file_get_contents('baseline.json'));
        self::assertStringContainsString('"magnitudes":[3]', (string) file_get_contents('baseline.json'));
    }

    #[Test]
    public function itKeepsEntriesThatCannotBeAppliedAndNamesTheirCommand(): void
    {
        $baseline = json_decode((string) file_get_contents('baseline.json'), true, flags: \JSON_THROW_ON_ERROR);
        $baseline['entries']['file:src/Accepted.php'] = [['channel' => 'gone.channel', 'count' => 1]];
        file_put_contents('baseline.json', json_encode($baseline, \JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));

        $update = $this->update(['--remove-stale' => true]);

        self::assertStringContainsString('1 entry cannot be applied and stays', $update->getDisplay());
        self::assertStringContainsString('gone.channel', (string) file_get_contents('baseline.json'));
        self::assertStringNotContainsString('cohesion.lcom', (string) file_get_contents('baseline.json'));
    }

    #[Test]
    public function itRefusesToCombineStaleRemovalWithAnotherUpdateMode(): void
    {
        foreach ([['--accept-new' => ['cohesion.lcom']], ['--record-exclusions' => true]] as $other) {
            $update = $this->update(['--remove-stale' => true, ...$other]);
            self::assertSame(3, $update->getStatusCode());
            self::assertStringContainsString('cannot be combined', $update->getErrorOutput());
        }
    }

    #[Test]
    public function itWritesNothingAfterAnIncompleteAnalysis(): void
    {
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        file_put_contents($this->root . '/src/Broken.php', "<?php\nclass {\n");
        $before = (string) file_get_contents('baseline.json');

        $update = $this->update(['--remove-stale' => true]);

        self::assertSame(4, $update->getStatusCode(), $update->getDisplay());
        self::assertSame($before, file_get_contents('baseline.json'));
    }

    /** A version 14 closure key is inert, not stale, and no writer converts the file while one remains. */
    #[Test]
    public function itWritesNothingWhileARetiredClosureEntryRemains(): void
    {
        $baseline = json_decode((string) file_get_contents('baseline.json'), true, flags: \JSON_THROW_ON_ERROR);
        $baseline['version'] = 14;
        $baseline['entries']['declaration:func::{closure#2}@src/Other.php'] = [['channel' => 'code-smell.debug-code', 'count' => 1]];
        file_put_contents('baseline.json', $before = json_encode($baseline, \JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));

        $update = $this->update(['--remove-stale' => true]);

        self::assertSame(3, $update->getStatusCode(), $update->getDisplay());
        self::assertStringContainsString('baseline:cleanup', $update->getErrorOutput());
        self::assertSame($before, file_get_contents('baseline.json'));
    }

    /** @param array<string, mixed> $options */
    private function update(array $options = []): CommandTester
    {
        return $this->invoke(BaselineUpdateCommand::class, ['baseline' => 'baseline.json', ...$options]);
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     */
    private function invoke(string $class, array $input): CommandTester
    {
        $container = $this->container ??= (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $manifest->beginInvocation();
        $command = $container->get($class);
        self::assertInstanceOf(Command::class, $command);
        (new Application())->addCommand($command);
        $tester = new CommandTester($command);
        $tester->execute(['--no-progress' => true, ...$input], ['capture_stderr_separately' => true]);

        return $tester;
    }

    /** A class of `$groups` method groups sharing no field, so its LCOM is that number. */
    private static function classOf(string $class, int $groups): string
    {
        $members = '';
        for ($index = 0; $index < $groups; ++$index) {
            $members .= \sprintf(' private int $f%1$d = 0; public function m%1$d(): void { ++$this->f%1$d; }', $index);
        }

        return \sprintf("<?php namespace App; final class %s {%s }\n", $class, $members);
    }
}
