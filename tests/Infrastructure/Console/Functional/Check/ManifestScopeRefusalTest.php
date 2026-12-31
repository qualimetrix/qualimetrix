<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(CheckCommand::class)]
final class ManifestScopeRefusalTest extends TestCase
{
    #[Test]
    public function itChecksTheDirectoryIdentityOfACaseVariantClassmapSuffix(): void
    {
        $root = sys_get_temp_dir() . '/qmx-classmap-case-' . bin2hex(random_bytes(6));
        $upper = $root . '/packages/hidden/Lib';
        $lower = $root . '/packages/hidden/lib';
        mkdir($root . '/src', 0o700, true);
        mkdir($root . '/packages/ok/lib', 0o700, true);
        mkdir($root . '/packages/empty', 0o700, true);
        mkdir($upper, 0o700, true);
        try {
            $same = is_dir($lower);
            if (!$same) {
                mkdir($lower);
                file_put_contents($lower . '/Z.php', '<?php namespace Z; class Z {}');
            }
            file_put_contents($root . '/src/A.php', '<?php namespace App; class A {}');
            file_put_contents($root . '/packages/ok/lib/B.php', '<?php namespace Other; class B {}');
            file_put_contents($upper . '/Y.php', '<?php namespace App\Y; class Y { public \App\A $a; }');
            foreach (['packages/*/*', 'packages/*/lib'] as $mask) {
                file_put_contents($root . '/composer.json', json_encode([
                    'autoload' => ['psr-4' => ['App\\' => 'src/'], 'classmap' => [$mask]],
                ], \JSON_THROW_ON_ERROR));
                $full = $this->checkClassmap($root, 0, paths: 'src, packages', band: 'warning: 5, error: 10');
                self::assertSame(2, $full['policy']['evaluated']);
            }
            $explicit = $this->checkClassmap($root, $same ? 2 : 4, paths: 'src, packages/ok/lib, packages/hidden/Lib');
            self::assertSame($same ? 'covered' : 'narrowed', $explicit['projectScope']['state']);
            self::assertSame($same ? 2 : 1, $explicit['policy']['evaluated']);
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    #[Test]
    public function itCannotCertifyClassmapCoverageWhenOnlyTheReadableSiblingMatches(): void
    {
        $root = sys_get_temp_dir() . '/qmx-classmap-' . bin2hex(random_bytes(6));
        $hidden = $root . '/packages/hidden';
        mkdir($root . '/src', 0o700, true);
        mkdir($root . '/packages/ok/lib', 0o700, true);
        mkdir($hidden . '/lib', 0o700, true);
        try {
            file_put_contents($root . '/src/A.php', '<?php namespace App; class A {}');
            file_put_contents($root . '/packages/ok/lib/B.php', '<?php namespace Other; class B {}');
            file_put_contents($hidden . '/lib/Y.php', '<?php namespace App\Y; class Y { public \App\A $a; }');
            $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src/'], 'classmap' => ['packages/*/lib']]];
            file_put_contents($root . '/composer.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
            $this->checkClassmap($root, 4);
            chmod($hidden, 0o000);
            clearstatcache(true);
            if (is_dir($hidden . '/lib')) {
                self::markTestSkipped('This process can traverse a non-searchable directory.');
            }
            $partial = $this->checkClassmap($root, 4);
            self::assertSame(1, $partial['policy']['evaluated']);
            self::assertSame(1, $partial['policy']['unjudged']);
            $miss = $this->checkClassmap($root, 4, 'App\Y');
            self::assertSame(2, $miss['policy']['unjudged']);
            self::assertSame([], $miss['violations']);
            chmod($hidden, 0o700);
            $this->checkClassmap($root, 4);
            $full = $this->checkClassmap($root, 2, full: true);
            self::assertSame(2, $full['policy']['evaluated']);
            self::assertSame(['coupling.cbo'], array_column($full['violations'], 'channel'));
            self::assertSame(1, $full['violations'][0]['metricValue']);

            chmod($hidden, 0o000);
            $manifest['autoload-dev']['classmap'] = $manifest['autoload']['classmap'];
            unset($manifest['autoload']['classmap']);
            file_put_contents($root . '/composer.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
            self::assertSame(2, $this->checkClassmap($root, 0)['policy']['evaluated']);
            $this->checkClassmap($root, 4, includeDev: true);
            chmod($hidden, 0o700);
            $this->checkClassmap($root, 2, includeDev: true, full: true);
        } finally {
            chmod($hidden, 0o700);
            (new Filesystem())->remove($root);
        }
    }

    /** @return array<string, mixed> */
    private function checkClassmap(string $root, int $exit, string $selector = 'App', bool $includeDev = false, bool $full = false, string $paths = 'src, packages/ok/lib', string $band = 'warning: 1, error: 1'): array
    {
        $additional = $full ? ', packages/hidden/lib' : '';
        $options = $includeDev ? 'include_autoload_dev: true' : '';
        file_put_contents($root . '/qmx.yaml', <<<YAML
            paths: [$paths$additional]
            $options
            rules:
              coupling.cbo:
                namespace:
                  selection: named
                  min_class_count: 1
                  limits:
                    'exact:$selector': { $band }
            YAML);
        $process = new Process([\PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--working-dir=' . $root, '--strict-policy', '--no-cache', '--workers=1', '--format=json']);
        $process->run();
        self::assertSame($exit, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, list<string>, int, ?string}> */
    public static function provideSourceScopes(): iterable
    {
        yield 'invalid defaults refuse' => ['{invalid', [], 3, null];
        yield 'array root defaults refuse' => ['[]', [], 3, null];
        yield 'all records rejected defaults refuse' => ['{"autoload":{"files":[false]}}', [], 3, null];
        yield 'partial inferred root judges measured files' => ['{"autoload":{"classmap":["",false]}}', [], 0, 'unknown'];
        yield 'same partial authored root judges' => ['{"autoload":{"classmap":["",false]}}', ['.'], 0, 'unknown'];
        yield 'invalid authored subset withholds' => ['{invalid', ['src'], 0, 'unmeasured'];
        yield 'invalid authored root judges' => ['{invalid', ['.'], 0, 'unknown'];
        yield 'no declared code withholds a subset' => ['{"name":"acme/demo"}', ['src'], 0, 'unmeasured'];
    }

    /** @param list<string> $paths */
    #[Test]
    #[DataProvider('provideSourceScopes')]
    public function itPublishesTheMeasuredVerdictOrRefusesUnusableDefaults(string $manifest, array $paths, int $exit, ?string $state): void
    {
        $root = sys_get_temp_dir() . '/qmx-manifest-scope-' . bin2hex(random_bytes(6));
        mkdir($root . '/src', 0777, true);
        file_put_contents($root . '/src/A.php', '<?php namespace App; final class A {}');
        file_put_contents($root . '/composer.json', $manifest);
        try {
            $process = new Process([\PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', ...$paths, '--working-dir=' . $root, '--no-cache', '--workers=0', '--format=json', '--fail-on=error']);
            $process->run();
            self::assertSame($exit, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $report = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            if ($state === null) {
                self::assertSame(3, $report['exit_code']);
                self::assertStringContainsString('Cannot infer analysis paths', $report['error']);
                self::assertArrayNotHasKey('projectScope', $report);
                self::assertStringContainsString('Cannot infer analysis paths', $process->getOutput());
            } else {
                self::assertSame($state, $report['projectScope']['state']);
                self::assertNotEmpty($report['projectScope']['reasons']);
                foreach ($report['projectScope']['reasons'] as $reason) {
                    if (isset($reason['source']) && ($reason['auxiliary'] ?? null) !== true) {
                        self::assertSame('composer.json', $reason['source']);
                    }
                }
                self::assertSame($state === 'unmeasured' ? [
                    'architecture.empty-template',
                    'architecture.unmatched-exclude',
                    'architecture.unmatched-type',
                    'architecture.unreachable-layer',
                    'cohesion.unmatched-exclude-method',
                    'coupling.unmatched-framework-namespace',
                    'discovery.unmatched-exclude',
                    'suppression.unmatched-namespace',
                    'suppression.unmatched-path',
                    'suppression.unmatched-rule-ledger',
                ] : [], $report['projectScope']['unjudgedChannels']);
            }
        } finally {
            unlink($root . '/src/A.php');
            unlink($root . '/composer.json');
            rmdir($root . '/src');
            rmdir($root);
        }
    }
}
