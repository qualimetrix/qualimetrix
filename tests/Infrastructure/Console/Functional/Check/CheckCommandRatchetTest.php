<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\FailingFindingList;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Process\Process;

/**
 * The ratchet as one run: a `fail_on` map fails on new warnings of the named
 * channels and on stale baseline entries, and `baseline:update --remove-stale`
 * settles the file.
 */
#[CoversClass(CheckCommand::class)]
#[CoversClass(FailingFindingList::class)]
final class CheckCommandRatchetTest extends TestCase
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
        $this->configure('fail_on: error');
        $generated = $this->invoke(BaselineGenerateCommand::class, ['baseline' => 'baseline.json']);
        self::assertSame(Command::SUCCESS, $generated->getStatusCode(), $generated->getDisplay());
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itCannotCompareTheGroupWhenAnotherFileIsUnreadable(): void
    {
        chmod('src/Other.php', 0o000);
        try {
            if (is_readable('src/Other.php')) {
                self::markTestSkipped('The current user can read a mode-zero file.');
            }
            $check = $this->check(['--format' => 'json']);
            self::assertSame(4, $check->getStatusCode());
            $data = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['not-compared'], array_column($data['violations'], 'baselineVerdict'));
            self::assertSame(['analysis-incomplete'], array_column($data['violations'], 'baselineReason'));
            self::assertSame(1, $data['baseline']['notCompared']);
            self::assertSame(0, $data['baseline']['stale']);
        } finally {
            chmod('src/Other.php', 0o600);
        }
    }

    #[Test]
    public function itCallsAnEntryStaleWhenOnlyTheThresholdChanged(): void
    {
        file_put_contents('qmx.yaml', str_replace('warning: 2,', 'warning: 6,', self::RULES));
        $check = $this->check(['--format' => 'json', '--show-stale' => true]);
        $data = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['baseline']['stale']);
        self::assertStringContainsString('1 baseline entries are stale', $check->getErrorOutput());
        self::assertStringNotContainsString('resolved', $check->getDisplay() . $check->getErrorOutput());
    }

    #[Test]
    public function itDoesNotCallAGroupOutsideTheRecordedPathsNew(): void
    {
        $this->invoke(BaselineGenerateCommand::class, ['baseline' => 'partial.json', 'paths' => ['src/Accepted.php']]);
        file_put_contents('src/Other.php', self::classOf('Other', 4));
        $check = $this->check(['--format' => 'json', '--baseline' => 'partial.json']);
        $data = json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $verdicts = array_column($data['violations'], 'baselineVerdict', 'file');
        self::assertSame('no-entry', $verdicts['src/Other.php']);
    }

    #[Test]
    public function itFailsOnANewWarningOfANamedChannelOnly(): void
    {
        file_put_contents($this->root . '/src/Fresh.php', self::classOf('Fresh', 3));
        file_put_contents($this->root . '/src/quiet.php', "<?php\n\$x = @file('x');\n");

        $this->configure("fail_on: {'cohesion.*': warning}");
        $check = $this->check(['--format' => 'json']);

        self::assertSame(1, $check->getStatusCode(), $check->getDisplay());
        self::assertCount(2, self::violations($check));
        self::assertStringContainsString("1 finding fails this run under fail_on:\n  cohesion.lcom  src/Fresh.php:", $check->getErrorOutput());
        self::assertStringNotContainsString('error-suppression', $check->getErrorOutput());
        self::assertStringNotContainsString('Warning:', $check->getErrorOutput());

        $this->configure('fail_on: error');
        $plain = $this->check(['--format' => 'json']);
        self::assertSame(0, $plain->getStatusCode());
        self::assertSame('', $plain->getErrorOutput());
    }

    #[Test]
    #[DataProvider('provideCommandLineWords')]
    public function itLetsTheCommandLineReplaceTheWholePolicy(string $word, int $exitCode): void
    {
        file_put_contents($this->root . '/src/Fresh.php', self::classOf('Fresh', 3));
        $this->configure("fail_on: {'cohesion.*': warning}");

        $check = $this->check(['--fail-on' => $word]);

        self::assertSame($exitCode, $check->getStatusCode(), $check->getDisplay());
        self::assertStringNotContainsString('under fail_on', $check->getErrorOutput());
    }

    /** @return iterable<string, array{string, int}> */
    public static function provideCommandLineWords(): iterable
    {
        yield 'none' => ['none', 0];
        yield 'error' => ['error', 0];
        yield 'warning' => ['warning', 1];
    }

    #[Test]
    public function itFailsOnAStaleEntryAndSettlesItInOneUpdate(): void
    {
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        $this->configure('fail_on: {baseline.unused-entry: warning}');

        $check = $this->check(['--format' => 'json']);
        self::assertSame(1, $check->getStatusCode(), $check->getDisplay());
        self::assertSame(['baseline.unused-entry'], array_column(self::violations($check), 'channel'));
        self::assertStringContainsString('  baseline.unused-entry  baseline.json  Baseline entry', $check->getErrorOutput());

        $this->invoke(BaselineUpdateCommand::class, ['baseline' => 'baseline.json', '--remove-stale' => true]);
        self::assertSame(0, $this->check()->getStatusCode());
    }

    /**
     * A narrow run cannot compare a run-dependent group, so the accepted
     * finding is published again and answers to the policy, as it does to
     * the plain word; the line says why it is there.
     */
    #[Test]
    public function itMarksAnAcceptedFindingANarrowRunCouldNotCompare(): void
    {
        $this->configure("fail_on: {'cohesion.*': warning, baseline.unused-entry: warning}");
        self::assertSame(0, $this->check()->getStatusCode());

        $narrow = $this->check(['paths' => ['src/Accepted.php']]);
        self::assertSame(1, $narrow->getStatusCode(), $narrow->getDisplay());
        self::assertStringContainsString('(not compared: outside-coverage)', $narrow->getErrorOutput());

        $this->commit();
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 4) . "// touched\n");
        Process::fromShellCommandline('git add src', $this->root)->mustRun();
        self::assertSame(0, $this->check(['--report' => 'git:staged'])->getStatusCode());
    }

    #[Test]
    public function itDoesNotCallEntriesOutsideANarrowRunStale(): void
    {
        $this->configure('fail_on: {baseline.unused-entry: warning}');

        self::assertSame(0, $this->check(['paths' => ['src/Other.php']])->getStatusCode());
        self::assertSame(0, $this->check(['--only-rule' => ['code-smell.error-suppression', 'baseline.unused-entry']])->getStatusCode());
    }

    /** Exit code and list come from one decision, so an unclassified class cannot fail the run unnamed. */
    #[Test]
    public function itNamesAConfigurationErrorThatFailsTheRunBesideAStaleEntry(): void
    {
        $this->configure("fail_on: {baseline.unused-entry: warning}\narchitecture:\n  coverage: warn\n  layers:\n    - {name: accepted, patterns: ['App\\Accepted']}\n");
        $rules = ['--only-rule' => ['cohesion.lcom', 'baseline.unused-entry', 'architecture.layer-declaration']];

        $alone = $this->check([...$rules, '--format' => 'json']);
        self::assertSame([null], array_column(self::violations($alone), 'baselineVerdict'));
        self::assertSame(2, $alone->getStatusCode(), $alone->getDisplay());
        self::assertStringContainsString("1 configuration error fails this run, whatever fail_on says:\n  architecture.coverage-gap  ", $alone->getErrorOutput());
        self::assertStringNotContainsString('under fail_on:', $alone->getErrorOutput());

        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        $both = $this->check($rules);
        self::assertSame(2, $both->getStatusCode(), $both->getDisplay());
        self::assertStringContainsString("  architecture.coverage-gap  ", $both->getErrorOutput());
        self::assertStringContainsString("1 finding fails this run under fail_on:\n  baseline.unused-entry  ", $both->getErrorOutput());
    }

    #[Test]
    public function itExitsFourWithoutAListWhenTheAnalysisIsIncomplete(): void
    {
        file_put_contents($this->root . '/src/Fresh.php', self::classOf('Fresh', 3));
        file_put_contents($this->root . '/src/Broken.php', "<?php\nclass {\n");
        $this->configure("fail_on: {'cohesion.*': warning}");

        $check = $this->check();

        self::assertSame(4, $check->getStatusCode(), $check->getDisplay());
        self::assertStringNotContainsString('this run under fail_on', $check->getErrorOutput());
    }

    #[Test]
    public function itFailsOnAStaleEntryOutsideTheGitScope(): void
    {
        $this->configure('fail_on: {baseline.unused-entry: warning}');
        file_put_contents($this->root . '/src/Accepted.php', self::classOf('Accepted', 1));
        $this->commitAndTouchOther();

        $check = $this->check(['--report' => 'git:staged']);

        self::assertSame(1, $check->getStatusCode(), $check->getDisplay());
        self::assertStringContainsString('  baseline.unused-entry  ', $check->getErrorOutput());
    }

    #[Test]
    public function itListsAtMostTwentyFindings(): void
    {
        file_put_contents($this->root . '/src/many.php', "<?php\n" . str_repeat("\$x = @file('x');\n", 23));
        $this->configure('fail_on: {code-smell.error-suppression: warning}');

        $error = $this->check()->getErrorOutput();

        self::assertStringContainsString('23 findings fail this run under fail_on:', $error);
        self::assertSame(20, substr_count($error, '  code-smell.error-suppression  '));
        self::assertStringContainsString("  ... and 3 more\n", $error);
    }

    private function commitAndTouchOther(): void
    {
        $this->commit();
        file_put_contents($this->root . '/src/Other.php', self::classOf('Other', 1) . "// touched\n");
        Process::fromShellCommandline('git add src', $this->root)->mustRun();
    }

    private function commit(): void
    {
        foreach (['git init -q', 'git add .', 'git -c user.name=t -c user.email=t@example.com commit -qm init'] as $command) {
            Process::fromShellCommandline($command, $this->root, ['GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => 'maintenance.auto', 'GIT_CONFIG_VALUE_0' => 'false'])->mustRun();
        }
    }

    private function configure(string $failOn): void
    {
        file_put_contents($this->root . '/qmx.yaml', self::RULES . $failOn . "\n");
    }

    /** @param array<string, mixed> $options */
    private function check(array $options = []): CommandTester
    {
        return $this->invoke(CheckCommand::class, ['--baseline' => 'baseline.json', '--no-snapshot' => true, ...$options]);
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

    /** @return list<array{channel: string}> */
    private static function violations(CommandTester $check): array
    {
        return json_decode($check->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['violations'];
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
