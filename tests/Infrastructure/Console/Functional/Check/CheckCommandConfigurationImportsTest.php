<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Symfony\Component\Process\Process;

/**
 * `imports` through the real binary: an entry resolves against the importing
 * file's directory, a path written inside it against the working directory,
 * and a refusal names the imported file together with its importer.
 */
#[CoversClass(CheckCommand::class)]
final class CheckCommandConfigurationImportsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qmx-check-imports-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o777, true);
        mkdir($this->directory . '/sub');
        file_put_contents($this->directory . '/src/Demo.php', "<?php\nnamespace Demo;\nfinal class Demo {}\n");
        file_put_contents($this->directory . '/sub/qmx.yaml', "imports: [base.yaml]\n");
        file_put_contents($this->directory . '/sub/base.yaml', "paths: [src]\n");
    }

    protected function tearDown(): void
    {
        foreach (['src/Demo.php', 'sub/qmx.yaml', 'sub/base.yaml', 'sub/team.yaml'] as $file) {
            @unlink($this->directory . '/' . $file);
        }
        @rmdir($this->directory . '/src');
        @rmdir($this->directory . '/sub');
        @rmdir($this->directory);
    }

    #[Test]
    public function itRefusesStrictWithoutObligationsBeforeClaimingTargets(): void
    {
        $targets = ['report.json', 'profile.json', 'run.log'];
        foreach ($targets as $target) {
            file_put_contents($this->directory . '/' . $target, 'original');
        }
        try {
            $process = $this->qmx('--strict-policy', '--format=json', '--fail-on=none', '--profile=profile.json', '--log-file=run.log', '--output=report.json');
            self::assertSame(3, $process->getExitCode());
            $diagnostic = $process->getOutput() . $process->getErrorOutput();
            self::assertStringContainsString('source: defaults, sub/base.yaml, sub/qmx.yaml, required: 0', $diagnostic);
            foreach ($targets as $target) {
                self::assertSame('original', file_get_contents($this->directory . '/' . $target));
            }
        } finally {
            foreach ($targets as $target) {
                unlink($this->directory . '/' . $target);
            }
        }
        $ordinary = $this->qmx('--format=json');
        self::assertSame(0, $ordinary->getExitCode());
        self::assertArrayNotHasKey('policy', json_decode($ordinary->getOutput(), true, flags: \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function itReportsProjectImportsWithoutInvocationOverridesAsPolicySources(): void
    {
        file_put_contents($this->directory . '/sub/team.yaml', "fail_on: none\n");
        file_put_contents($this->directory . '/sub/base.yaml', <<<'YAML'
            imports: [strict]
            paths: [src]
            rules:
              coupling.ce:
                namespace:
                  enabled: true
                  selection: all
                  limits:
                    'exact:Demo': {warning: 3, error: 5}
            YAML);

        $process = $this->qmx('--format=json', '--preset=./sub/team.yaml');
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['defaults', 'strict', 'sub/base.yaml', 'sub/qmx.yaml'], $report['policy']['sources']);
    }

    #[Test]
    public function itRefusesAuthoredNarrowingIncludingHiddenAliasesAndEquivalentPaths(): void
    {
        foreach (['src', '--cyclomatic-warning=10', '--circular-deps', '--report-strict', '--only-rule=complexity.*', '--preset=strict', '--include-generated', '--no-suppression-annotations'] as $option) {
            $process = $this->qmx('--strict-policy', '--format=json', $option);
            self::assertSame(3, $process->getExitCode(), $option);
            $error = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR)['error'];
            self::assertStringContainsString('--strict-policy', $error);
            self::assertStringContainsString($option === 'src' ? 'positional paths' : explode('=', $option)[0], $error);
        }
    }

    #[Test]
    public function itReadsTheImportBesideTheConfigFileAndItsPathsFromTheWorkingDirectory(): void
    {
        $json = $this->qmx('--format=json');
        self::assertSame(0, $json->getExitCode(), $json->getErrorOutput());
        /** @var array{summary: array{filesAnalyzed: int}} $report */
        $report = json_decode($json->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['summary']['filesAnalyzed']);

        $verbose = $this->qmx('-v');
        self::assertStringContainsString('Configuration loaded from: defaults, sub/base.yaml, sub/qmx.yaml, cli', $verbose->getOutput() . $verbose->getErrorOutput());
    }

    #[Test]
    public function itNamesTheImporterOfAMissingFileInTheJsonEnvelope(): void
    {
        file_put_contents($this->directory . '/sub/qmx.yaml', "imports: [base.yaml, missing.yaml]\n");

        $process = $this->qmx('--format=json');

        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        /** @var array{error: string, source: list<array{kind: string, name: string, imported_by: mixed}>} $envelope */
        $envelope = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Configuration error: Configuration file "sub/missing.yaml" (imported by configuration file "sub/qmx.yaml") was not found or is not accessible.', $envelope['error']);
        self::assertSame(
            [['kind' => 'file', 'name' => 'sub/missing.yaml', 'imported_by' => ['kind' => 'file', 'name' => 'sub/qmx.yaml', 'imported_by' => null]]],
            $envelope['source'],
        );
    }

    #[Test]
    public function itNamesBothImportersOfAMissingNestedFileInTheJsonEnvelope(): void
    {
        file_put_contents($this->directory . '/sub/base.yaml', "imports: [missing.yaml]\n");

        $process = $this->qmx('--format=json');

        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        /** @var array{source: list<array<string, mixed>>} $envelope */
        $envelope = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(
            [['kind' => 'file', 'name' => 'sub/missing.yaml', 'imported_by' => ['kind' => 'file', 'name' => 'sub/base.yaml', 'imported_by' => ['kind' => 'file', 'name' => 'sub/qmx.yaml', 'imported_by' => null]]]],
            $envelope['source'],
        );
    }

    #[Test]
    public function itAppliesABuiltInPresetImportedByNameWithoutThePresetOption(): void
    {
        file_put_contents($this->directory . '/sub/base.yaml', "paths: [src]\nimports: [strict]\n");

        $process = $this->qmx('-v');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('Configuration loaded from: defaults, strict, sub/base.yaml, sub/qmx.yaml, cli', $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function itNamesTheMistakesOfThePresetTheImportTheRootAndAnOptionInOneRun(): void
    {
        file_put_contents($this->directory . '/sub/team.yaml', "format: nope\n");
        file_put_contents($this->directory . '/sub/base.yaml', "cache: {ttl: 1}\n");
        file_put_contents($this->directory . '/sub/qmx.yaml', "imports: [base.yaml]\nbogus: 1\n");

        $process = $this->qmx('--format=json', '--preset=./sub/team.yaml', '--fail-on=maybe');

        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        /** @var array{position: ?array{path: list<string>}, source: list<array<string, mixed>>, further_errors: list<array{position: ?array{path: list<string>}, source: list<array<string, mixed>>}>} $envelope */
        $envelope = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        $all = [$envelope, ...$envelope['further_errors']];
        self::assertSame(
            [['format'], ['cache', 'ttl'], ['bogus'], null],
            array_map(static fn(array $one): ?array => $one['position']['path'] ?? null, $all),
        );
        $root = ['kind' => 'file', 'name' => 'sub/qmx.yaml', 'imported_by' => null];
        self::assertSame(
            [
                [['kind' => 'preset', 'name' => './sub/team.yaml', 'imported_by' => null]],
                [['kind' => 'file', 'name' => 'sub/base.yaml', 'imported_by' => $root]],
                [$root],
                [['kind' => 'cli', 'name' => '--fail-on', 'imported_by' => null]],
            ],
            array_column($all, 'source'),
        );
    }

    private function qmx(string ...$options): Process
    {
        $process = new Process(
            [\PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--config=sub/qmx.yaml', '--workers=0', '--no-cache', '--no-ansi', ...$options],
            $this->directory,
        );
        $process->run();

        return $process;
    }
}
