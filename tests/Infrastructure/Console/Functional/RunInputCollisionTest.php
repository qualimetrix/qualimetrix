<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\ComposerDiscoveryStage;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\RunSetup\Execution\RunConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Tester\CommandTester;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

/**
 * A command that writes a file refuses, before it writes, a target that is the
 * Composer manifest or a source the run analyses, and a report on standard
 * output that the shell opened on any file the run reads.
 */
#[CoversClass(ComposerDiscoveryStage::class)]
#[CoversClass(RunConfigurationPreparation::class)]
#[CoversClass(RunTargets::class)]
final class RunInputCollisionTest extends TestCase
{
    private const string MANIFEST = '{"name": "demo/app", "autoload": {"psr-4": {"Demo\\\\": "src/"}}}';
    private const string SOURCE = "<?php\n\nnamespace Demo;\n\nfinal class Source {}\n";
    private const string GENERATED = "<?php\n\n// @generated\n\nnamespace Demo;\n\nfinal class Generated {}\n";

    private string $directory;
    private string $originalCwd;

    protected function setUp(): void
    {
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $this->originalCwd = $cwd;
        $this->directory = sys_get_temp_dir() . '/qmx-run-input-collision-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o777, true);
        file_put_contents($this->directory . '/composer.json', self::MANIFEST);
        file_put_contents($this->directory . '/src/Source.php', self::SOURCE);
        file_put_contents($this->directory . '/src/Generated.php', self::GENERATED);
        link($this->directory . '/src/Source.php', $this->directory . '/Alias.php');
        symlink('src/Source.php', $this->directory . '/Link.php');
        file_put_contents($this->directory . '/qmx.yaml', "paths: [src]\n");
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        self::remove($this->directory);
    }

    /**
     * @param class-string<Command> $commandClass
     * @param array<string, mixed> $input
     */
    #[Test]
    #[DataProvider('writesOverARunInput')]
    public function itRefusesAWriteOverAFileTheRunReads(string $commandClass, array $input, string $named): void
    {
        $tester = $this->execute($commandClass, $input);

        // A JSON envelope escapes the quotes the input is named with.
        $answer = str_replace('\\"', '"', $tester->getDisplay() . $tester->getErrorOutput());
        self::assertSame(3, $tester->getStatusCode(), $answer);
        self::assertStringContainsString($commandClass === BaselineGenerateCommand::class ? 'is ' . $named . '; a baseline cannot replace' : $named . ' name the same input target', $answer);
        $this->assertInputsIntact();
    }

    /** @return iterable<string, array{class-string<Command>, array<string, mixed>, string}> */
    public static function writesOverARunInput(): iterable
    {
        $kinds = [
            'Composer manifest' => ['composer.json', 'composer.json'],
            'analysed source' => ['src/Source.php', 'source file "src/Source.php"'],
            'analysed source under another spelling' => ['./src/../src/Source.php', 'source file "src/Source.php"'],
            'symlink to an analysed source' => ['Link.php', 'source file "src/Source.php"'],
            'hard link of an analysed source' => ['Alias.php', 'source file "src/Source.php"'],
            'manifest under another spelling' => ['src/../composer.json', 'composer.json'],
            'source excluded as generated' => ['src/Generated.php', 'source file "src/Generated.php"'],
        ];
        $check = ['--format' => 'json', '--workers' => '0', '--no-cache' => true];
        foreach ($kinds as $kind => [$file, $named]) {
            foreach (['--output', '--profile', '--log-file'] as $option) {
                yield "check {$option} over the {$kind}" => [CheckCommand::class, [...$check, $option => $file], $named];
            }
            yield "snapshot:export --output over the {$kind}" => [SnapshotExportCommand::class, ['--output' => $file], $named];
            yield "baseline:generate over the {$kind}" => [BaselineGenerateCommand::class, ['--workers' => '0', 'baseline' => $file, '--force' => true], $named];
        }
    }

    #[Test]
    public function itRefusesAWriteOverAManifestThatDeclaresNoCode(): void
    {
        file_put_contents($this->directory . '/composer.json', '{"name": "demo/app"}');

        $tester = $this->execute(CheckCommand::class, ['--workers' => '0', '--no-cache' => true, '--output' => 'composer.json']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('--output and composer.json name the same input target', $tester->getErrorOutput());
        self::assertSame('{"name": "demo/app"}', file_get_contents($this->directory . '/composer.json'));
    }

    #[Test]
    public function itWritesANewFileAmongTheAnalysedSources(): void
    {
        $tester = $this->execute(CheckCommand::class, ['--format' => 'json', '--workers' => '0', '--no-cache' => true, '--output' => 'src/report.json']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('"summary"', (string) file_get_contents($this->directory . '/src/report.json'));
        $this->assertInputsIntact();
    }

    /** @param list<string> $arguments */
    #[Test]
    #[DataProvider('standardOutputOpenedOnARunInput')]
    public function itRefusesAReportOnStandardOutputOpenedOnAFileTheRunReads(array $arguments, string $file, string $named): void
    {
        $before = (string) file_get_contents($this->directory . '/' . $file);
        $run = ChildProcess::run(
            ['/bin/sh', '-c', 'file=$1; shift; exec "$@" >> "$file"', 'sh', $file, \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', ...$arguments, '--workers=0', '--no-cache'],
            $this->directory,
        );

        self::assertSame(3, $run['exitCode'], $run['stderr']);
        self::assertStringContainsString('standard output and ' . $named . ' name the same input target', $run['stderr']);
        self::assertSame($before, file_get_contents($this->directory . '/' . $file), 'Nothing, not even the refusal, reaches standard output');
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function standardOutputOpenedOnARunInput(): iterable
    {
        yield 'check report appended to the configuration' => [['check', '--format=json'], 'qmx.yaml', 'configuration file "qmx.yaml"'];
        yield 'check report appended to the manifest' => [['check'], 'composer.json', 'composer.json'];
        yield 'check report appended to an analysed source' => [['check', '--format=json'], 'src/Source.php', 'source file "src/Source.php"'];
        yield 'graph appended to an analysed source' => [['snapshot:export'], 'src/Source.php', 'source file "src/Source.php"'];
        yield 'check report appended to a source, with a colliding profile' => [['check', '--format=json', '--profile=composer.json'], 'src/Source.php', 'source file "src/Source.php"'];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function explicitDescriptors(): iterable
    {
        foreach (['php://stdout', 'php://fd/1', '/dev/fd/1'] as $target) {
            foreach (['src/Source.php', 'Alias.php', 'composer.json', 'qmx.yaml'] as $file) {
                yield "{$target} over {$file}" => [$target, $file, '>>'];
            }
        }
        yield 'stderr over source' => ['php://stderr', 'src/Source.php', '2>>'];
        yield 'third descriptor over source' => ['/dev/fd/3', 'Alias.php', '3>>'];
    }

    #[Test]
    #[DataProvider('explicitDescriptors')]
    public function itKeepsTheRefusalAndVerboseDiagnosticsOffRedirectedInputs(string $target, string $file, string $redirect): void
    {
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'file=$1; shift; exec "$@" ' . $redirect . ' "$file"', 'sh', $file,
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--format=json', '-vv',
            '--workers=0', '--no-cache', '--output=' . $target,
        ], $this->directory);

        self::assertSame(3, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('same input target', $redirect === '>>' ? $run['stderr'] : $run['stdout']);
        self::assertSame("paths: [src]\n", file_get_contents('qmx.yaml'));
        $this->assertInputsIntact();
    }

    #[Test]
    public function itKeepsANamedReportAvailableWhenBothStandardStreamsAreAnInput(): void
    {
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" >>Alias.php 2>&1', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--format=json', '-vv',
            '--workers=0', '--no-cache', '--output=report.json',
        ], $this->directory);

        $this->assertInputsIntact();
        self::assertSame(0, $run['exitCode']);
        self::assertStringContainsString('"summary"', (string) file_get_contents('report.json'));
    }

    #[Test]
    public function itKeepsBothChannelsSilentOnMergedInputCollision(): void
    {
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" >>composer.json 2>&1', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--format=json', '-vv',
            '--workers=0', '--no-cache', '--output=php://stdout',
        ], $this->directory);

        self::assertSame(3, $run['exitCode']);
        $this->assertInputsIntact();
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function earlyRefusals(): iterable
    {
        yield 'check failed import' => ['check', ['src', '--format=json'], "imports: [missing.yaml]\n"];
        yield 'export failed import' => ['snapshot:export', ['--format=json'], "imports: [missing.yaml]\n"];
        yield 'show failed import' => ['snapshot:show', ['--format=json'], "imports: [missing.yaml]\n"];
        yield 'directives failed import' => ['directives', ['--format=json'], "imports: [missing.yaml]\n"];
        yield 'Finding before Check runtime' => ['check', ['src', '--format=json', '--output=result'], "rules:\n  architecture.unassigned-class:\n    mode: error\n"];
        foreach (['check', 'snapshot:export'] as $command) {
            $prefix = $command === 'check' ? '' : '--path=';
            yield "{$command} invalid path" => [$command, [$prefix . 'src', $prefix . 'missing', '--format=json'], ''];
            yield "{$command} discovery" => [$command, [$prefix . 'vendor', '--output=result'], ''];
        }
    }

    /** @param list<string> $arguments */
    #[Test]
    #[DataProvider('earlyRefusals')]
    public function itProtectsBothChannelsBeforeDiscoveryAndValidation(string $command, array $arguments, string $extra): void
    {
        mkdir('vendor');
        $original = "paths: [src]\n" . $extra;
        file_put_contents('qmx.yaml', $original);
        foreach (['>>qmx.yaml 2>safe', '>safe 2>>qmx.yaml'] as $redirect) {
            $run = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" ' . $redirect, 'sh',
                \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $command, ...$arguments, '--workers=0', '--no-cache',
            ], $this->directory);
            self::assertSame($original, file_get_contents('qmx.yaml'), $redirect);
            self::assertSame(3, $run['exitCode'], (string) file_get_contents('safe'));
            self::assertFileDoesNotExist('result');
            if ($extra !== '' || \in_array('missing', $arguments, true) || \in_array('--path=missing', $arguments, true)) {
                self::assertNotSame('', file_get_contents('safe'));
            }
        }
    }

    #[Test]
    public function itProtectsPartialConfigurationAcrossFailedImports(): void
    {
        file_put_contents('qmx.yaml', "imports: [base.yaml]\n");
        file_put_contents('base.yaml', "paths: [\n");
        link('base.yaml', 'import-alias');
        foreach (['check', 'rules', 'snapshot:export'] as $command) {
            foreach (['import-alias', 'composer.json'] as $target) {
                $original = file_get_contents($target);
                $run = ChildProcess::run([
                    '/bin/sh', '-c', 'file=$1; shift; exec "$@" >> "$file" 2>&1', 'sh', $target,
                    \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $command, ...($command === 'rules' ? [] : ['--format=json']),
                ], $this->directory);
                self::assertSame(3, $run['exitCode']);
                self::assertSame($original, file_get_contents($target), $command . ' ' . $target);
            }
        }
    }

    #[Test]
    public function itRefusesToReplaceALoadedDiagnosticDistFile(): void
    {
        $original = "paths: [src]\n";
        file_put_contents('qmx.dist.yaml', $original);
        $tester = $this->execute(CheckCommand::class, ['--workers' => '0', '--no-cache' => true, '--output' => 'qmx.dist.yaml']);
        self::assertSame(3, $tester->getStatusCode());
        self::assertStringContainsString('configuration input', $tester->getErrorOutput());
        self::assertSame($original, file_get_contents('qmx.dist.yaml'));
    }

    #[Test]
    public function itProtectsAnExistingReportBeforeFindingResolutionAndGraphValidation(): void
    {
        file_put_contents('result', 'KEEP');
        link('result', 'alias');
        file_put_contents('qmx.yaml', "paths: [src]\nrules:\n  architecture.unassigned-class:\n    mode: error\n");
        foreach (['check', 'snapshot:export'] as $command) {
            $args = $command === 'check' ? ['src'] : ['--path=src', '--direction=invalid'];
            foreach (['>>alias 2>safe', '>safe 2>>alias'] as $redirect) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', 'exec "$@" ' . $redirect, 'sh',
                    \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $command, ...$args, '--format=json', '--output=result',
                ], $this->directory);
                self::assertSame(3, $run['exitCode']);
                self::assertSame('KEEP', file_get_contents('result'));
                self::assertSame('KEEP', file_get_contents('alias'));
                self::assertNotSame('', file_get_contents('safe'));
            }
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function protectedAnswerFiles(): iterable
    {
        yield 'unknown command' => [['chek', '--output=REPORT'], 'result'];
        yield 'unknown command descriptor' => [['chek', '--output=php://fd/3'], 'result'];
        yield 'early preset' => [['check', '-dmissing', '--preset=ci', '--preset', 'qmx.yaml'], 'qmx.yaml'];
        yield 'partial preset' => [['check', '--preset=ci', '--unknown', '--preset=qmx.yaml'], 'qmx.yaml'];
        yield 'bound config' => [['check', '--config=qmx.yaml', '--unknown'], 'qmx.yaml'];
        yield 'bound baseline' => [['check', '--baseline=result', '--exclude-path=src'], 'result'];
        yield 'early sweep' => [['directives', '-cqmx.yaml', '--sweep=bad'], 'qmx.yaml'];
        yield 'explicit source' => [['directives', 'missing', 'src/Source.php', '--sweep=bad'], 'Alias.php'];
        yield 'preset list' => [['check', '--preset=ci', '--preset=bogus,,qmx.yaml', '--unknown'], 'qmx.yaml'];
        yield 'missing working directory' => [['check', '-d', 'missing', '--output=php://fd/3'], 'result'];
        yield 'invalid working directory' => [['check', '--working-dir=map', '--output=REPORT'], 'result'];
        yield 'empty working directory' => [['check', '--working-dir=', '--output=REPORT'], 'result'];
        yield 'descriptor binding' => [['check', '--output=php://fd/3', '--unknown'], 'result'];
        yield 'descriptor early refusal' => [['check', '--output=/dev/fd/3', 'missing'], 'result'];
        yield 'directives configuration' => [['directives', 'src'], 'qmx.yaml'];
        yield 'directives source alias' => [['directives', 'src'], 'Alias.php'];
        yield 'layer assignment configuration' => [['snapshot:views:assignment', 'Demo\Source'], 'qmx.yaml'];
        yield 'rename binding' => [['baseline:rename-channels', 'result'], 'result'];
        yield 'rename invalid map' => [['baseline:rename-channels', 'result', 'map'], 'map'];
    }

    /** @param list<string> $arguments */
    #[Test]
    #[DataProvider('protectedAnswerFiles')]
    public function itProtectsKnownFilesBeforeStandardAnswers(array $arguments, string $file): void
    {
        file_put_contents('result', 'KEEP');
        file_put_contents('map', 'INVALID');
        $arguments = str_replace('--output=REPORT', '--output=' . $this->directory . '/result', $arguments);
        link($file, 'redirect');
        $before = file_get_contents($file);
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" 3>>result >>redirect', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $arguments[0], '--format=json', ...\array_slice($arguments, 1),
        ], $this->directory);

        self::assertSame($before, file_get_contents($file));
        self::assertSame(3, $run['exitCode'], $run['stderr']);
        self::assertNotSame('', $run['stderr']);
    }

    #[Test]
    public function itProtectsFilesBeforeGlyphConfiguration(): void
    {
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'QMX_ASCII=bad exec "$@" >>qmx.yaml', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--format=json', '--config=qmx.yaml',
        ], $this->directory);
        self::assertSame(3, $run['exitCode']);
        self::assertSame("paths: [src]\n", file_get_contents('qmx.yaml'));
        self::assertNotSame('', $run['stderr']);
    }

    #[Test]
    public function itProtectsBoundConfigurationFromTextDiagnostics(): void
    {
        link('qmx.yaml', 'redirect');
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" 2>>redirect', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--format=text', '--config=qmx.yaml', '--unknown',
        ], $this->directory);
        self::assertSame(3, $run['exitCode']);
        self::assertSame("paths: [src]\n", file_get_contents('qmx.yaml'));
    }

    #[Test]
    public function itUsesTheBoundFileInTheEffectiveDirectory(): void
    {
        file_put_contents('first', 'KEEP');
        file_put_contents('src/first', 'OTHER');
        file_put_contents('src/last', 'LAST');
        foreach (['first', 'src/first', 'src/last'] as $redirect) {
            $run = ChildProcess::run([
                '/bin/sh', '-c', 'file=$1; shift; exec "$@" >> "$file"', 'sh', $redirect,
                \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '-d', 'src', '--format=json',
                '--config=first', '-vclast', '--unknown',
            ], $this->directory);
            self::assertSame(3, $run['exitCode']);
            self::assertSame('LAST', file_get_contents('src/last'));
            if ($redirect !== 'src/last') {
                self::assertStringContainsString('exit_code', (string) file_get_contents($redirect));
            } else {
                self::assertNotSame('', $run['stderr']);
            }
        }
    }

    #[Test]
    public function itUsesTheSelectedFormatForLateRefusals(): void
    {
        foreach (['text', 'json'] as $last) {
            $first = $last === 'json' ? 'text' : 'json';
            foreach ([true, false] as $merged) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', $merged ? 'exec "$@" 2>&1' : 'exec "$@"', 'sh',
                    \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', 'src', '-v',
                    '--format=' . $first, '-f' . $last, '--report=bad', '--no-cache', '--workers=0',
                ], $this->directory);
                self::assertSame(3, $run['exitCode']);
                if ($last === 'json') {
                    self::assertSame(3, json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR)['exit_code']);
                } else {
                    self::assertStringNotContainsString('exit_code', $run['stdout']);
                    self::assertStringContainsString('Invalid report scope', $merged ? $run['stdout'] : $run['stderr']);
                }
            }
        }
    }

    #[Test]
    public function itUsesTheResolvedYamlFormatBeforeOutputValidation(): void
    {
        file_put_contents('qmx.yaml', "paths: [src]\nformat: json\n");
        $run = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--output=src', '--no-cache', '--workers=0',
        ], $this->directory);
        self::assertSame(3, $run['exitCode']);
        self::assertSame(3, json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR)['exit_code']);
    }

    #[Test]
    public function itAllowsWarningsOnlyAlongsideLineOrientedCheckReports(): void
    {
        rename('qmx.yaml', 'backup-qmx.yml');
        foreach (['text', 'summary', 'github', 'health', 'json', 'checkstyle', 'html'] as $format) {
            $run = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" 2>&1', 'sh',
                \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', 'src',
                '--format=' . $format, '--workers=0', '--no-cache', '--no-progress',
            ], $this->directory);
            self::assertSame(0, $run['exitCode'], $run['stdout']);
            self::assertSame(\in_array($format, ['text', 'summary', 'github', 'health'], true), str_contains($run['stdout'], 'Warning: Ignored'), $format);
            if ($format === 'json') {
                self::assertTrue(json_validate($run['stdout']), $run['stdout']);
            }
        }
    }

    #[Test]
    public function itKeepsConfigurationWarningsOnMergedTextOnly(): void
    {
        rename('qmx.yaml', 'backup-qmx.yml');
        foreach (['text', 'quiet', 'json'] as $mode) {
            $run = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" 2>&1', 'sh',
                \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'directives', 'src',
                '--format=' . ($mode === 'json' ? 'json' : 'text'), ...($mode === 'quiet' ? ['-q'] : []),
            ], $this->directory);
            self::assertSame(0, $run['exitCode'], $run['stdout']);
            self::assertSame($mode === 'text', str_contains($run['stdout'], 'backup-qmx.yml'));
            if ($mode === 'json') {
                self::assertTrue(json_validate($run['stdout']));
            }
        }
    }

    #[Test]
    public function itProtectsTheReportDuringBinding(): void
    {
        file_put_contents('result', 'KEEP');
        link('result', 'alias');
        foreach ([
            ['check', '--output=result', '--unknown'],
            ['check', '--output=first', '--output=result', '--unknown'],
            ['check', '-voresult', '--exclude-path=src'],
            ['snapshot:export', '-o', 'result', '--unknown'],
            ['snapshot:export', '--unknown', '--output=result'],
        ] as $arguments) {
            foreach (['>>alias 2>safe' => 'json', '>safe 2>>alias' => 'text'] as $redirect => $format) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', 'exec "$@" ' . $redirect, 'sh',
                    \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $arguments[0], 'src', '--format=' . $format, ...\array_slice($arguments, 1),
                ], $this->directory);
                self::assertSame(3, $run['exitCode']);
                self::assertSame('KEEP', file_get_contents('alias'), implode(' ', $arguments) . $redirect);
                if ($format === 'json') {
                    self::assertNotSame('', file_get_contents('safe'));
                }
            }
        }
    }

    #[Test]
    public function itScopesRetiredOptionProtectionToOneStandaloneInvocation(): void
    {
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        file_put_contents('123', 'KEEP');
        $file = fopen('123', 'ab');
        self::assertIsResource($file);
        $options = ['--format' => 'json', '--output' => 123, '--exclude-path' => 'src'];
        try {
            self::assertSame(3, $command->run(new ArrayInput($options), new StreamOutput($file)));
            self::assertSame('KEEP', file_get_contents('123'));
        } finally {
            fclose($file);
        }
        $next = new BufferedOutput();
        self::assertSame(3, $command->run(new ArrayInput($options), $next));
        self::assertSame(3, json_decode($next->fetch(), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
    }

    #[Test]
    #[TestWith(['json'])]
    #[TestWith(['dot'])]
    public function itExplainsIncompleteGraphsOnMergedStreams(string $format): void
    {
        file_put_contents('src/Broken.php', '<?php broken syntax');
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" >combined 2>&1', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:export', '--path=src', '--format=' . $format, '--workers=0', '--no-cache',
        ], $this->directory);
        self::assertSame(4, $run['exitCode'], (string) file_get_contents('combined'));
        $message = (string) file_get_contents('combined');
        self::assertStringContainsString('Analysis incomplete', $message);
        self::assertStringContainsString('Broken.php:', $message);
        self::assertStringNotContainsString('digraph', $message);
        self::assertStringNotContainsString('"nodes"', $message);
    }

    #[Test]
    public function itKeepsNamedReportRefusalsOffStreamsAlreadyUsedForDiagnostics(): void
    {
        file_put_contents('result', 'KEEP');
        foreach ([[], ['--format=json']] as $options) {
            file_put_contents('qmx.yaml', "paths: [src]\n" . ($options === [] ? "format: json\n" : ''));
            foreach (['merged', 'split', 'quiet', 'clean'] as $mode) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', $mode === 'split' ? 'exec "$@"' : 'exec "$@" 2>&1', 'sh',
                    \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', 'src', '--output=result',
                    '--report=bad', '--no-cache', '--workers=0', ...$options,
                    ...match ($mode) {
                        'quiet' => ['-q'],
                        'clean' => [],
                        default => ['-v'],
                    },
                ], $this->directory);
                self::assertSame(3, $run['exitCode']);
                self::assertSame('KEEP', file_get_contents('result'));
                if ($mode === 'merged') {
                    self::assertStringContainsString('Configuration loaded', $run['stdout']);
                    self::assertStringContainsString('Invalid report scope', $run['stdout']);
                    self::assertStringNotContainsString('exit_code', $run['stdout']);
                } else {
                    self::assertSame(3, json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR)['exit_code']);
                }
            }
        }
    }

    #[Test]
    public function itKeepsMergedDiagnosticsAvailableForTextRefusalsAndIndependentReports(): void
    {
        $command = [
            '/bin/sh', '-c', 'exec "$@" >combined 2>&1', 'sh',
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', 'src', '--no-cache', '--workers=0', '--no-progress',
        ];
        $text = ChildProcess::run([...$command, 'missing', '--format=text'], $this->directory);
        self::assertSame(3, $text['exitCode']);
        self::assertStringContainsString('missing', (string) file_get_contents('combined'));
        $json = ChildProcess::run([...$command, 'missing', '--format=json'], $this->directory);
        self::assertSame(3, $json['exitCode']);
        self::assertSame(3, json_decode((string) file_get_contents('combined'), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        $success = ChildProcess::run([...$command, '--format=json', '--output=result'], $this->directory);
        self::assertSame(0, $success['exitCode']);
        self::assertStringContainsString('Report written to', (string) file_get_contents('combined'));
        self::assertStringContainsString('"summary"', (string) file_get_contents('result'));
    }

    private function assertInputsIntact(): void
    {
        self::assertSame(self::MANIFEST, file_get_contents($this->directory . '/composer.json'));
        self::assertSame(self::SOURCE, file_get_contents($this->directory . '/src/Source.php'));
        self::assertSame(self::GENERATED, file_get_contents($this->directory . '/src/Generated.php'));
    }

    /**
     * @param class-string<Command> $commandClass
     * @param array<string, mixed> $input
     */
    private function execute(string $commandClass, array $input): CommandTester
    {
        $container = (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $manifest->beginInvocation();
        $command = $container->get($commandClass);
        self::assertInstanceOf($commandClass, $command);
        $tester = new CommandTester($command);
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::remove($path . '/' . $entry);
        }
        rmdir($path);
    }
}
