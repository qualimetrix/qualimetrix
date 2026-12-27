<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\SiteFinding;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(CircularDependencyRule::class)]
#[CoversClass(SiteFinding::class)]
final class CycleSiteControlTest extends TestCase
{
    private const string EDGE = 'architecture.cycle-edge';
    private const string RULE = 'architecture.circular-dependency';
    private const string SOURCE = 'src/A.php';
    private const string SUBJECT = 'declaration:class:App\A@src/A.php';
    private string $cwd;
    private string $root;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->root = TempDirectory::create('qmx-class-cycle-');
        chdir($this->root);
        mkdir('src');
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents('qmx.yaml', "rules:\n  architecture.circular-dependency:\n    direct_as_error: false\n");
        file_put_contents(self::SOURCE, '<?php namespace App; class A { function a(){ new B(); new B(); } }');
        file_put_contents('src/B.php', '<?php namespace App; class B { public A $a; }');
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itAcceptsOnlyTheNewSitesAndBreachesEveryUseEvenOnTheSameLine(): void
    {
        $this->execute(BaselineGenerateCommand::class, ['--only-rule' => [self::RULE . ':project']]);
        $summary = self::entries();
        self::assertSame(['project:'], array_keys($summary));
        $this->execute(BaselineUpdateCommand::class, ['--accept-new' => [self::EDGE]]);
        $updated = self::entries();
        self::assertSame($summary['project:'], $updated['project:']);
        self::assertCount(3, $updated);
        self::assertSame(2, $updated[self::SUBJECT][0]['count']);
        $accepted = file_get_contents('baseline.json');
        $this->execute(BaselineUpdateCommand::class, ['--accept-new' => [self::EDGE]]);
        self::assertSame($accepted, file_get_contents('baseline.json'));
        file_put_contents(self::SOURCE, '<?php namespace App; class A { function a(){ new B(); new B(); new B(); } }');
        $rows = $this->check(['--baseline' => 'baseline.json'], 2);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertSame(1, $row['line']);
            self::assertSame('worsened', $row['baselineVerdict']);
            self::assertSame(2, $row['acceptedLevel']['count']);
            self::assertSame('error', $row['severity']);
            self::assertSame(0, $row['techDebtMinutes']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'ratchet' => ['ratchet'];
        yield 'suppress' => ['suppress'];
    }

    #[Test]
    #[DataProvider('modes')]
    public function itRequiresFullEvidenceForADecreaseOrDisappearance(string $mode): void
    {
        $this->execute(BaselineGenerateCommand::class, ['--mode' => $mode]);
        $before = file_get_contents('baseline.json');
        file_put_contents(self::SOURCE, '<?php namespace App; class A { function a(){ new B(); } }');
        $narrow = ['paths' => [self::SOURCE]];
        $this->execute(BaselineCleanupCommand::class, $narrow, 3);
        $cleanup = $this->execute(BaselineCleanupCommand::class, [...$narrow, '--force' => true]);
        self::assertStringNotContainsString('stale: nothing reported for this identity', $cleanup->getDisplay());
        $this->execute(BaselineUpdateCommand::class, [...$narrow, '--force' => true]);
        self::assertSame($before, file_get_contents('baseline.json'));
        $this->execute(BaselineUpdateCommand::class);
        self::assertSame(1, self::entries()[self::SUBJECT][0]['count']);
        $cleanup = $this->execute(BaselineCleanupCommand::class, ['--rule-opt' => [self::RULE . ':max-cycle-size=1']]);
        self::assertSame(3, substr_count($cleanup->getDisplay(), 'stale: nothing reported for this identity'));
    }

    #[Test]
    public function itCannotAcceptNewSitesFromAnIncompleteCycleAnalysis(): void
    {
        file_put_contents('src/Other.php', '<?php namespace App; class Other {}');
        $this->execute(BaselineGenerateCommand::class, ['--only-rule' => [self::RULE . ':project']]);
        $before = file_get_contents('baseline.json');
        $accept = ['--accept-new' => [self::EDGE], '--force' => true];
        $narrow = $this->execute(BaselineUpdateCommand::class, [...$accept, 'paths' => [self::SOURCE, 'src/B.php']]);
        self::assertSame(2, substr_count($narrow->getDisplay(), '(outside-coverage)'));
        self::assertSame($before, file_get_contents('baseline.json'));
        file_put_contents('src/Other.php', '<?php class Other {');
        $this->execute(BaselineUpdateCommand::class, $accept, 4);
        self::assertSame($before, file_get_contents('baseline.json'));
    }

    #[Test]
    public function itCannotTightenSitesAfterAParseFailure(): void
    {
        $this->execute(BaselineGenerateCommand::class);
        $before = file_get_contents('baseline.json');
        file_put_contents(self::SOURCE, '<?php namespace App; class A { function a(){ new B(); } }');
        file_put_contents('src/Broken.php', '<?php class Broken {');
        $rows = $this->check(['--baseline' => 'baseline.json'], 4);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertSame('not-compared', $row['baselineVerdict']);
            self::assertSame('analysis-incomplete', $row['baselineReason']);
        }
        foreach ([BaselineCleanupCommand::class, BaselineUpdateCommand::class] as $command) {
            $this->execute($command, ['--force' => true], 4);
            self::assertSame($before, file_get_contents('baseline.json'));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function suppressions(): iterable
    {
        yield 'path' => [''];
        yield 'site' => [self::EDGE];
        yield 'prefix' => ['architecture.*'];
        yield 'blanket' => ['*'];
    }

    #[Test]
    #[DataProvider('suppressions')]
    public function itHidesOnlyTheOutgoingSitesAndKeepsTheOriginalCounts(string $selector): void
    {
        if ($selector === '') {
            file_put_contents('qmx.yaml', "    suppress_paths: [{exact: src/A.php}]\n", \FILE_APPEND);
        } else {
            file_put_contents(self::SOURCE, "<?php namespace App;\n/** @qmx-ignore {$selector} -- fixture */\nclass A { function a(){ new B(); new B(); } }");
        }
        $rows = $this->check();
        self::assertCount(2, $rows);
        $messages = array_column($rows, 'message', 'channel');
        self::assertStringContainsString('2 identities, 3 sites', $messages[self::RULE]);
        self::assertSame('src/B.php', array_column($rows, 'file', 'channel')[self::EDGE]);
    }

    #[Test]
    public function itDoesNotMultiplyIncomingSitesByTargetDeclarations(): void
    {
        file_put_contents('src/Duplicate.php', '<?php namespace App; class B { public A $a; }');
        $rows = $this->check(['--only-rule' => [self::EDGE]]);
        self::assertCount(4, $rows);
        self::assertCount(3, array_unique(array_column($rows, 'occurrence')));
        self::assertCount(3, array_unique(array_column($rows, 'subject')));
    }

    #[Test]
    public function itPreservesAnImportedSwitchThroughNullAndHonoursALaterCliWrite(): void
    {
        file_put_contents('policy.yaml', "rules:\n  architecture.circular-dependency:\n    report_edges: false\n    direct_as_error: false\n");
        file_put_contents('qmx.yaml', "imports: [policy.yaml]\nrules:\n  architecture.circular-dependency:\n    report_edges: null\n");
        self::assertSame([self::RULE], array_column($this->check(), 'channel'));
        $only = ['--only-rule' => [self::EDGE]];
        $refusal = $this->execute(CheckCommand::class, $only, 3);
        self::assertStringContainsString('policy.yaml', $refusal->getErrorOutput() . $refusal->getDisplay());
        $this->execute(CheckCommand::class, ['--only-rule' => [self::EDGE, self::RULE . ':project']], 3);
        $rows = $this->check([...$only, '--rule-opt' => [self::RULE . ':report-edges=true']]);
        self::assertSame(array_fill(0, 3, self::EDGE), array_column($rows, 'channel'));
    }

    #[Test]
    public function itNamesTheCliSwitchThatDisabledTheSelectedSites(): void
    {
        $switch = self::RULE . ':report-edges=false';
        foreach ([[self::EDGE], [self::EDGE, self::RULE . ':project']] as $selectors) {
            $tester = $this->execute(CheckCommand::class, ['--only-rule' => $selectors, '--rule-opt' => [$switch]], 3);
            self::assertStringContainsString('--rule-opt=' . $switch . ' (the command line)', $tester->getErrorOutput() . $tester->getDisplay());
        }
    }

    #[Test]
    public function itCapsRepeatedSitesByTheirIndividualRank(): void
    {
        unlink('src/B.php');
        file_put_contents(self::SOURCE, <<<'PHP'
            <?php
            namespace App;
            class A {
                public function f() {
                    new B();
                    new C();
                    new B();
                }
            }
            class B { public A $a; }
            class C { public A $a; }
            PHP);
        $only = ['--only-rule' => [self::EDGE]];
        $json = $this->execute(CheckCommand::class, [...$only, '--format-opt' => ['limit=1'], '--top' => '5']);
        $report = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([5, 6, 7, 10, 11], array_column($report['topIssues'], 'line'));
        self::assertSame([5], array_column($report['violations'], 'line'));
        $detail = $this->execute(CheckCommand::class, [...$only, '--format' => 'text', '--detail' => '1'])->getDisplay();
        self::assertStringContainsString('src/A.php:5', $detail);
        self::assertStringNotContainsString('src/A.php:6', $detail);
        self::assertStringContainsString('... and 4 more', $detail);
    }

    #[Test]
    public function itCanMuteAnEarlierSelectedSiteLevelWithoutDisablingTheSummary(): void
    {
        file_put_contents('selection.yaml', "only_rules: [architecture.cycle-edge, 'architecture.circular-dependency:project']\n");
        file_put_contents('qmx.yaml', "imports: [selection.yaml]\nrules:\n  architecture.circular-dependency:\n    report_edges: false\n    direct_as_error: false\n");
        $rows = $this->check(['--only-rule' => []]);
        self::assertSame([self::RULE], array_column($rows, 'channel'));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function entries(): array
    {
        return json_decode((string) file_get_contents('baseline.json'), true, flags: \JSON_THROW_ON_ERROR)['entries'];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<array<string, mixed>>
     */
    private function check(array $options = [], int $exit = 0): array
    {
        $tester = $this->execute(CheckCommand::class, $options, $exit);
        return json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['violations'];
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $options
     */
    private function execute(string $class, array $options = [], int $exit = 0): CommandTester
    {
        $command = (new ContainerFactory())->create()->get($class);
        self::assertInstanceOf($class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => ['src'],
            '--only-rule' => [self::RULE],
            '--workers' => '0',
            '--no-cache' => true,
            '--no-progress' => true,
            ...($class === CheckCommand::class ? ['--format' => 'json'] : ['baseline' => 'baseline.json']),
            ...$options,
        ], ['capture_stderr_separately' => true]);
        self::assertSame($exit, $tester->getStatusCode(), $tester->getErrorOutput() . $tester->getDisplay());
        return $tester;
    }
}
