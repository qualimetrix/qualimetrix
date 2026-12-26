<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\RepositoryEntrypoints;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** What a workflow gets from the action, which the smoke job of this repository takes from its checkout. */
final class GithubActionTest extends TestCase
{
    private const string TWO_FINDINGS = "<?php\nnamespace Shop;\n\nfunction run(string \$code): void\n{\n    eval(\$code);\n    var_dump(\$code);\n}\n";

    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/qmx-action-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->dumpFile($this->project . '/src/run.php', self::TWO_FINDINGS);
        $files->dumpFile($this->project . '/vendor/bin/qmx', \sprintf("#!/bin/sh\nexec %s %s \"\$@\" --no-cache --no-snapshot\n", escapeshellarg(\PHP_BINARY), escapeshellarg(self::root() . '/bin/qmx')));
        $files->chmod($this->project . '/vendor/bin/qmx', 0o755);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    #[Test]
    public function itIsShownInTheManualAtTheLatestRelease(): void
    {
        self::assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', (string) file_get_contents(self::root() . '/CHANGELOG.md'), $latest));

        foreach (['ci-cd/github-actions', 'getting-started/quick-start'] as $page) {
            foreach (['.md', '.ru.md'] as $language) {
                preg_match_all('/uses: qualimetrix\/qualimetrix@(\S+)/', (string) file_get_contents(self::root() . '/manual/' . $page . $language), $shown);
                self::assertSame(['v' . $latest[1]], array_values(array_unique($shown[1])), $page . $language);
            }
        }
    }

    #[Test]
    #[TestWith(['text', '2'])]
    #[TestWith(['json', '2'])]
    #[TestWith(['sarif', '2'])]
    #[TestWith(['gitlab', '2'])]
    #[TestWith(['github', ''])]
    #[TestWith(['suppressed', ''])]
    public function itCountsTheViolationsOfTheReport(string $format, string $violations): void
    {
        self::assertSame(['violations' => $violations, 'exit-code' => '2'], $this->outputs($format));
    }

    #[Test]
    #[TestWith(['text'])]
    #[TestWith(['json'])]
    public function itCountsNothingWithoutAReport(string $format): void
    {
        file_put_contents($this->project . '/qmx.yaml', "unknown_key: 1\n");

        self::assertSame(['violations' => '', 'exit-code' => '3'], $this->outputs($format));
    }

    #[Test]
    #[TestWith(['text'])]
    #[TestWith(['json'])]
    #[TestWith(['sarif'])]
    #[TestWith(['gitlab'])]
    public function itDoesNotCountAFileThatCouldNotBeAnalysed(string $format): void
    {
        file_put_contents($this->project . '/src/broken.php', "<?php\nfunction (");

        self::assertSame(['violations' => '2', 'exit-code' => '4'], $this->outputs($format));
    }

    #[Test]
    #[TestWith(['{"require-dev": {"qualimetrix/qualimetrix": "^0.36"}}', false])]
    #[TestWith(['{"require": {"php": ">=8.4"}}', true])]
    public function itInstallsDevDependenciesWhereTheProjectRequiresThePackage(string $manifest, bool $withoutDev): void
    {
        file_put_contents($this->project . '/composer.json', $manifest);
        $this->runStep('Install dependencies');

        self::assertSame($withoutDev, str_contains($this->composerCalls(), ' --no-dev'));
    }

    #[Test]
    #[TestWith(['v0.37.0', 'qualimetrix/qualimetrix:0.37.0'])]
    #[TestWith(['main', 'qualimetrix/qualimetrix'])]
    public function itInstallsTheReleaseItWasTakenFrom(string $ref, string $package): void
    {
        (new Filesystem())->remove($this->project . '/vendor');
        $this->runStep('Run Qualimetrix', ['QMX_FORMAT' => 'text', 'QMX_ACTION_REF' => $ref]);

        self::assertStringContainsString('global require ' . $package . ' --', $this->composerCalls());
    }

    /** @return array<string, string> */
    private function outputs(string $format): array
    {
        $log = $this->runStep('Run Qualimetrix', ['QMX_FORMAT' => $format]);

        self::assertFileExists($this->project . '/output', $log);
        $outputs = [];
        foreach (explode("\n", trim((string) file_get_contents($this->project . '/output'))) as $line) {
            [$name, $value] = explode('=', $line, 2);
            $outputs[$name] = $value;
        }

        return $outputs;
    }

    /**
     * Runs a step as GitHub does for `shell: bash`, with a composer that only records its calls.
     *
     * @param array<string, string> $environment
     */
    private function runStep(string $name, array $environment = []): string
    {
        $composer = $this->project . '/tools/composer';
        (new Filesystem())->dumpFile($composer, \sprintf("#!/bin/sh\necho \"\$*\" >> %s\n", escapeshellarg($this->project . '/composer-calls')));
        chmod($composer, 0o755);

        $steps = array_column(Yaml::parseFile(self::root() . '/action.yml')['runs']['steps'], null, 'name');
        self::assertSame('bash', $steps[$name]['shell']);
        $run = new Process(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $steps[$name]['run']], $this->project, $environment + [
            'QMX_PATHS' => 'src/', 'QMX_BASELINE' => '', 'QMX_CONFIG' => '', 'QMX_ACTION_REF' => '', 'GITHUB_OUTPUT' => $this->project . '/output',
            'PATH' => \dirname($composer) . ':' . getenv('PATH'),
        ]);
        $run->run();

        return $run->getOutput() . $run->getErrorOutput();
    }

    private function composerCalls(): string
    {
        return (string) file_get_contents($this->project . '/composer-calls');
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }
}
