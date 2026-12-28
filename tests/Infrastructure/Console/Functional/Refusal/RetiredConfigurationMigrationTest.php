<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Refusal;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;

use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\TestSupport\WorkingDirectory\RunsFromRepositoryRoot;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A file written for an old version names the size of its migration in one
 * run, not one mistake per run.
 */
#[CoversClass(RefusalPresenter::class)]
final class RetiredConfigurationMigrationTest extends TestCase
{
    use RunsFromRepositoryRoot;

    private const string ANALYSED_PATH = 'tests/Infrastructure/Console/Fixtures/parses_with_no_findings.php';

    private const string OLD_FILE = <<<'YAML'
        exclude:
          - src/Generated
        exclude_paths:
          - src/Entity
        exclude_namespaces:
          - App\Tests
        format: text-verbose
        coupling:
          framework-namespaces:
            - Symfony
            - Doctrine
        disabled_rules:
          - design.lcom
        rules:
          complexity.cyclomatic:
            method: {warning: 10, error: 20}
          complexity.npath:
            method: {warning: 200}
          coupling.cbo:
            exclude_namespaces: [App\Shared]
            exclude_paths: [src/Kernel.php]
          code-smell.unused-private:
            exclude_namespaces: [App\Entity]
          duplication.code-duplication:
            min_lines: 10
        YAML;

    /** Everything that can be told without curing another mistake, in reading order. */
    private const array MISTAKES = [
        'exclude.0',
        'exclude_paths',
        'exclude_namespaces',
        'format',
        'coupling.framework-namespaces.0',
        'coupling.framework-namespaces.1',
        'rules.complexity.cyclomatic',
        'rules.complexity.npath.method',
        'rules.coupling.cbo.exclude_namespaces',
        'rules.coupling.cbo.exclude_paths',
        'rules.code-smell.unused-private.exclude_namespaces',
        'rules.duplication.code-duplication',
    ];

    private ?string $path = null;

    protected function tearDown(): void
    {
        if ($this->path !== null) {
            unlink($this->path);
            $this->path = null;
        }
    }

    #[Test]
    public function itNamesEveryIndependentMistakeOfAnOldFileInOneRun(): void
    {
        $tester = self::tester(CheckCommand::class);
        $tester->execute($this->arguments(self::OLD_FILE) + ['--format' => 'json'], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertSame(['error', 'exit_code', 'position', 'source', 'manual', 'further_errors'], array_keys($envelope));
        $all = [$envelope, ...$envelope['further_errors']];
        self::assertSame(self::MISTAKES, array_map(static fn(array $one): string => implode('.', $one['position']['path']), $all));
        foreach ($all as $one) {
            self::assertStringStartsWith('Configuration error: ', $one['error']);
            self::assertSame([['kind' => 'file', 'name' => $this->path, 'imported_by' => null]], $one['source']);
        }
    }

    #[Test]
    public function itPrintsTheSameMistakesFromAnotherCommandThatReadsTheConfiguration(): void
    {
        $tester = self::tester(DirectivesCommand::class);

        $tester->execute($this->arguments(self::OLD_FILE), ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertSame(\count(self::MISTAKES), substr_count($tester->getErrorOutput(), 'Configuration error: '));
        self::assertStringContainsString(\sprintf('%d configuration errors. ', \count(self::MISTAKES)), $tester->getErrorOutput());
    }

    /** Patterns are compiled after the merge: the excluded paths first, then both suppressions together. */
    #[Test]
    public function itNamesEveryInvalidRootPatternOfOneStageTogether(): void
    {
        $exclude = "exclude: [{regex: '('}, {exact: a, subtree: b}]\n";
        $suppress = "suppress_paths: [{subtree: /x}, {regex: '('}]\nsuppress_namespaces: [{regex: '['}]\n";

        self::assertSame(['exclude.0.regex', 'exclude.1'], $this->refusedPositions($exclude . $suppress));
        self::assertSame(['suppress_paths.0.subtree', 'suppress_paths.1.regex', 'suppress_namespaces.0.regex'], $this->refusedPositions($suppress));
        self::assertSame(['suppress_paths.0.subtree'], $this->refusedPositions("suppress_paths: [{subtree: /x}]\n"));
    }

    /**
     * Were a refused word or entry dropped, the run would go on under the
     * default policy instead of ending here.
     *
     * @param list<string> $expected
     */
    #[Test]
    #[TestWith(['fail_on: loud', ['fail_on']])]
    #[TestWith(['fail_on: {complexity.ccn: loud}', ['fail_on.complexity.ccn']])]
    #[TestWith(['fail_on: {ghost.rule: warning}', ['fail_on.ghost.rule']])]
    #[TestWith(['fail_on: {default: loud, complexity.ccn: info, bogus.rule: warning}', ['fail_on.default', 'fail_on.complexity.ccn']])]
    #[TestWith(['fail_on: {ghost.rule: warning, complexity.ccn: error, phantom.*: none}', ['fail_on.ghost.rule', 'fail_on.phantom.*']])]
    #[TestWith(["fail_on: {complexity.ccn: loud}\nbogus: 1", ['fail_on.complexity.ccn', 'bogus']])]
    public function itNeverReplacesARefusedExitPolicyWithTheDefault(string $document, array $expected): void
    {
        self::assertSame($expected, $this->refusedPositions($document));
    }

    #[Test]
    #[TestWith(['architecture.unreached-declaration', true])]
    #[TestWith(['architecture.layer-violation', false])]
    public function itQualifiesSeverityAdviceWhenRefusingInfo(string $rule, bool $fromCli): void
    {
        $tester = self::tester(CheckCommand::class);
        $arguments = $this->arguments($fromCli ? '{}' : 'fail_on: info');
        if ($fromCli) {
            $arguments['--fail-on'] = 'info';
        }
        $tester->execute($arguments + ['--only-rule' => [$rule], '--format' => 'json'], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('report-only', $envelope['error']);
        self::assertStringContainsString('only if "qmx rules" lists a severity option for that rule', $envelope['error']);
    }

    /** The word on the command line replaces the policy, not the judgement of the file that wrote another. */
    #[Test]
    public function itNamesARefusedPolicyWordUnderACommandLineWord(): void
    {
        self::assertSame(['fail_on.complexity.ccn', 'fail_on.default'], $this->refusedPositions('fail_on: {complexity.ccn: loud, default: loud}', ['--fail-on' => 'none']));
    }

    /** Names are judged once the document is sound, thresholds once the names are. */
    #[Test]
    public function itNamesUnknownSelectorsTogetherAndThenRefusedThresholdsTogether(): void
    {
        $names = "disabled_rules: [design.lcom, ghost.rule]\n";
        $bands = "rules:\n  complexity.npath: {callable: {warning: 1500}}\n  size.method-count: {warning: 45}\n";

        self::assertSame(['disabled_rules.0', 'disabled_rules.1'], $this->refusedPositions($names . $bands));
        self::assertSame(['rules.complexity.npath.callable.warning', 'rules.size.method-count.warning'], $this->refusedPositions($bands));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private function refusedPositions(string $document, array $options = []): array
    {
        $tester = self::tester(CheckCommand::class);
        $tester->execute($this->arguments($document) + $options + ['--format' => 'json'], ['capture_stderr_separately' => true]);
        self::assertSame(3, $tester->getStatusCode());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        $positions = [];
        foreach ([$envelope, ...$envelope['further_errors']] as $one) {
            $positions[] = implode('.', $one['position']['path']);
        }

        return $positions;
    }

    /** @return array<string, mixed> */
    private function arguments(string $document): array
    {
        if ($this->path === null) {
            $path = tempnam(sys_get_temp_dir(), 'qmx-old-file-');
            self::assertNotFalse($path);
            $this->path = $path;
        }
        file_put_contents($this->path, $document);

        return ['paths' => [self::ANALYSED_PATH], '--config' => $this->path];
    }

    /** @param class-string<CheckCommand|DirectivesCommand> $class */
    private static function tester(string $class): CommandTester
    {
        $container = self::container();
        $command = $container->get($class);
        self::assertInstanceOf($class, $command);
        $presenter = $container->get(RefusalPresenter::class);
        self::assertInstanceOf(RefusalPresenter::class, $presenter);
        (new Application(new ErrorStream(), $presenter, static fn() => new ComposerManifestReader()))->addCommand($command);

        return new CommandTester($command);
    }

    private static function container(): ContainerBuilder
    {
        $container = (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $manifest->beginInvocation();

        return $container;
    }
}
