<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Integration;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationResolutionRequest;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Loader\YamlConfigLoader;
use Qualimetrix\Analysis\Configuration\Pipeline\ConfigurationPipeline;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\CliStage;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\ComposerDiscoveryStage;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\ConfigFileStage;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\DefaultsStage;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\PresetStage;
use Qualimetrix\Analysis\Configuration\Preset\PresetResolver;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Tests\Analysis\Configuration\Support\LayeredDocument;
use WeakReference;

#[CoversClass(ConfigurationPipeline::class)]
final class ConfigurationPipelineIntegrationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qmx-pipeline-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        @unlink($this->directory . '/composer.json');
        @unlink($this->directory . '/qmx.yaml');
        @unlink($this->directory . '/qmx.yaml.bak');
        @unlink($this->directory . '/qmx.dist.yaml');
        @unlink($this->directory . '/team.yaml');
        @unlink($this->directory . '/base.yaml');
        @rmdir($this->directory);
    }

    #[Test]
    public function itProtectsEachInputBeforeReadingTheRefusedImport(): void
    {
        $files = [
            'composer.json' => '{}',
            'team.yaml' => '{}',
            'qmx.yaml' => 'imports: [base.yaml]',
            'base.yaml' => '{}',
        ];
        $expected = [];
        foreach ($files as $name => $contents) {
            $path = $this->directory . '/' . $name;
            file_put_contents($path, $contents);
            $expected[] = FileIdentity::ofRegularFile(stat($path));
        }

        $seen = [];
        try {
            $this->pipeline()->resolve(new ConfigurationResolutionRequest(
                AbsolutePath::fromString($this->directory),
                presetNames: ['./team.yaml'],
                protect: function (FileIdentity $file) use (&$seen, $expected): void {
                    $seen[] = $file;
                    if ($expected[3]?->sameAs($file) === true) {
                        // Change the opened file and replace its name before the loader reads.
                        $path = $this->directory . '/base.yaml';
                        file_put_contents($path, 'invalid: [');
                        rename($path, $this->directory . '/qmx.yaml.bak');
                        file_put_contents($path, '{}');
                    }
                },
            ));
            self::fail('The opened import should have failed to parse.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('Failed to parse configuration file "base.yaml"', $refusal->summary());
            self::assertEquals($expected, $seen);
        }
    }

    #[Test]
    public function itProtectsDiagnosticReadsWithoutRetainingTheObserver(): void
    {
        $expected = [];
        foreach (['qmx.yaml' => '{}', 'qmx.dist.yaml' => 'imports: [base.yaml]', 'base.yaml' => 'invalid: ['] as $name => $contents) {
            $path = $this->directory . '/' . $name;
            file_put_contents($path, $contents);
            $expected[] = FileIdentity::ofRegularFile(stat($path));
        }

        $pipeline = $this->pipeline();
        $seen = [];
        $protect = static function (FileIdentity $file) use (&$seen): void {
            $seen[] = $file;
        };
        $observer = WeakReference::create($protect);
        $document = $pipeline->resolve(new ConfigurationResolutionRequest(AbsolutePath::fromString($this->directory), protect: $protect));
        unset($protect);

        self::assertCount(1, $document->diagnostics());
        self::assertEquals($expected, $seen);
        self::assertNull($observer->get());
    }

    #[Test]
    public function itRetainsSourcesAndExposesTheirResolvedAndDiscoveryOutputs(): void
    {
        file_put_contents($this->directory . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($this->directory . '/qmx.yaml', "paths: [lib]\nexclude: [{subtree: build}]\nfail_on: warning\n");

        $document = $this->pipeline()->resolve(new ConfigurationResolutionRequest(
            AbsolutePath::fromString($this->directory),
            null,
            [],
            ['paths' => ['app'], 'fail_on' => 'error'],
        ));

        self::assertSame(['defaults', 'composer.json', 'qmx.yaml', 'cli'], $document->appliedSources());
        self::assertSame(['app'], $document->resolved()->get('paths')?->plain());
        self::assertSame('error', $document->resolved()->get('fail_on', 'default')?->plain());
        self::assertSame([['subtree' => 'build']], $document->resolved()->get('exclude')?->plain());
        self::assertSame(['src'], $document->discoveredProductionAutoloadTargets());
        $this->expectException(LogicException::class);
        $document->resolved()->get('discovered_autoload_paths');
    }

    #[Test]
    public function itProvidesOnlyProvenanceForZeroConfiguration(): void
    {
        $document = $this->pipeline()->resolve(new ConfigurationResolutionRequest(AbsolutePath::fromString($this->directory)));

        self::assertSame(['defaults'], $document->appliedSources());
        self::assertNull($document->resolved()->get('paths'));
        self::assertSame([], $document->discoveredProductionAutoloadTargets());
        self::assertSame([], $document->discoveredDevelopmentAutoloadTargets());
    }

    /** A notice about an ignored near name applies no source of its own. */
    #[Test]
    public function itListsNoSourceForANearNameNotice(): void
    {
        touch($this->directory . '/qmx.yaml.bak');

        $document = $this->pipeline()->resolve(new ConfigurationResolutionRequest(AbsolutePath::fromString($this->directory)));

        self::assertSame(['defaults'], $document->appliedSources());
        self::assertCount(1, $document->diagnostics());
        self::assertStringContainsString('qmx.yaml.bak', $document->diagnostics()[0]->message);
    }

    #[Test]
    public function itAppliesTheDistFileWhenNoLocalFileExists(): void
    {
        file_put_contents($this->directory . '/qmx.dist.yaml', "fail_on: warning\n");

        $document = $this->pipeline()->resolve(new ConfigurationResolutionRequest(AbsolutePath::fromString($this->directory)));

        self::assertSame(['defaults', 'qmx.dist.yaml'], $document->appliedSources());
        self::assertSame('warning', $document->resolved()->get('fail_on', 'default')?->plain());
        self::assertSame([], $document->diagnostics());
    }

    #[Test]
    public function itFingerprintsOrderedAnalysisRootsAndTheirWritersOnly(): void
    {
        $pipeline = $this->pipeline();
        $root = AbsolutePath::fromString($this->directory);
        $file = $this->directory . '/qmx.yaml';
        $request = new ConfigurationResolutionRequest($root);
        $yaml = "paths: [app, lib]\ninclude_generated: true\n";
        file_put_contents($file, $yaml);
        $document = $pipeline->resolve($request);
        $digest = $document->observationFingerprint(500, 100_000);
        self::assertNotNull($digest);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $digest);

        file_put_contents($file, "format: json\nparallel: {workers: 2}\ncache: {enabled: false}\nmemory_limit: 512M\n" . $yaml);
        $delivery = new ConfigurationResolutionRequest($root, cliValues: ['fail_on' => 'warning']);
        self::assertSame($digest, $pipeline->resolve($delivery)->observationFingerprint(500, 100_000));

        foreach ([
            "paths: [lib, app]\ninclude_generated: true\n",
            "include_generated: true\npaths: [app, lib]\n",
            "paths: [app, lib]\ninclude_generated: false\n",
            $yaml . "exclude: [{subtree: build}]\n",
        ] as $mutation) {
            file_put_contents($file, $mutation);
            $changed = $pipeline->resolve($request)->observationFingerprint(500, 100_000);
            self::assertNotNull($changed);
            self::assertNotSame($digest, $changed, $mutation);
        }
        self::assertSame($digest, $document->observationFingerprint(500, 100_000));
    }

    #[Test]
    public function itBindsNestedRuleWritesAndTheirOrder(): void
    {
        $pipeline = $this->pipeline();
        $request = new ConfigurationResolutionRequest(AbsolutePath::fromString($this->directory));
        $digests = [];
        foreach ([
            "  complexity.ccn: {callable: {warning: 12}}\n  complexity.npath: ~",
            "  complexity.ccn: {callable: {warning: 13}}\n  complexity.npath: ~",
            "  complexity.npath: ~\n  complexity.ccn: {callable: {warning: 12}}",
        ] as $rules) {
            file_put_contents($this->directory . '/qmx.yaml', "rules:\n" . $rules . "\n");
            $digest = $pipeline->resolve($request)->observationFingerprint(500, 100_000);
            self::assertNotNull($digest);
            self::assertNotContains($digest, $digests);
            $digests[] = $digest;
        }
    }

    #[Test]
    public function itBindsCliOptionsAndPriorWritesAcrossDeliveryOnlyLayers(): void
    {
        $pipeline = $this->pipeline();
        $root = AbsolutePath::fromString($this->directory);
        $cli = static fn(string $option): ConfigurationResolutionRequest => new ConfigurationResolutionRequest(
            $root,
            cliValues: ['include_generated' => true],
            cliOptionNames: ['include_generated' => $option],
        );
        $request = $cli('--include-generated');
        $digest = $pipeline->resolve($request)->observationFingerprint(500, 100_000);
        self::assertNotNull($digest);
        self::assertNotSame($digest, $pipeline->resolve($cli('--other'))->observationFingerprint(500, 100_000));
        $changed = new ConfigurationResolutionRequest(
            $root,
            cliValues: ['include_generated' => false],
            cliOptionNames: ['include_generated' => '--include-generated'],
        );
        self::assertNotSame($digest, $pipeline->resolve($changed)->observationFingerprint(500, 100_000));

        $file = $this->directory . '/qmx.yaml';
        file_put_contents($file, "format: text\n");
        self::assertSame($digest, $pipeline->resolve($request)->observationFingerprint(500, 100_000));
        file_put_contents($file, "include_generated: true\n");
        self::assertNotSame($digest, $pipeline->resolve(new ConfigurationResolutionRequest($root))->observationFingerprint(500, 100_000));
        $overridden = $pipeline->resolve($request)->observationFingerprint(500, 100_000);
        file_put_contents($file, "include_generated: false\n");
        self::assertNotSame($overridden, $pipeline->resolve($request)->observationFingerprint(500, 100_000));
    }

    private function pipeline(): ConfigurationPipeline
    {
        $pipeline = new ConfigurationPipeline(LayeredDocument::standaloneSections());
        $pipeline->addStage(new CliStage());
        $pipeline->addStage(new PresetStage(new YamlConfigLoader(), new PresetResolver()));
        $pipeline->addStage(new ConfigFileStage(new YamlConfigLoader()));
        $pipeline->addStage(new DefaultsStage());
        $pipeline->addStage(new ComposerDiscoveryStage(new ComposerManifestReader()));

        return $pipeline;
    }
}
