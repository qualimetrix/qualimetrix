<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\ScopeBudget;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CaptureInvocation::class)]
#[CoversClass(ScopeBudget::class)]
final class ScopeBudgetTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-scope-budget-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        file_put_contents($this->root . '/src/A.php', '<?php class A extends ExternalBase {}');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itCapturesWithoutPlacementRequests(): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php class A {}');
        self::assertInstanceOf(AnalysisObservation::class, $this->capture(entries: 100_000));
    }

    #[Test]
    public function itBoundsRemovedNamesAndTheirAncestorsBeforeRetainingTheRoster(): void
    {
        $file = $this->root . '/src/Excluded.php';
        file_put_contents($file, '<?php namespace Removed1; class X {}');
        self::assertInstanceOf(AnalysisObservation::class, $this->capture());
        file_put_contents($this->root . '/src/A.php', '<?php class A {}');
        $names = array_map(static fn(int $i): string => "namespace Removed$i; class X {}", range(1, 2000));
        file_put_contents($file, '<?php ' . implode("\n", $names));
        self::assertSame(CaptureRefusal::Observation, $this->capture());
        $names = array_map(static fn(int $i): string => "namespace N$i\\Child; class X {}", range(1, 300));
        file_put_contents($file, '<?php ' . implode("\n", $names));
        self::assertSame(CaptureRefusal::Observation, $this->capture());
    }

    #[Test]
    public function itChargesTheBytesOfEachRetainedPrefix(): void
    {
        $namespace = implode('\\', array_fill(0, 100, 'RepeatedSegment'));
        file_put_contents($this->root . '/src/Excluded.php', "<?php namespace $namespace; class X {}");
        self::assertSame(CaptureRefusal::Observation, $this->capture(bytes: 50000));
        self::assertInstanceOf(AnalysisObservation::class, $this->capture());
    }

    #[Test]
    public function itChargesManifestMappingsEvenWhenTheTargetsCoincide(): void
    {
        $prefixes = [];
        for ($i = 0; $i < 600; ++$i) {
            $prefixes["App$i\\"] = 'src/';
        }
        file_put_contents($this->root . '/composer.json', json_encode(['autoload' => ['psr-4' => $prefixes]], \JSON_THROW_ON_ERROR));
        self::assertSame(CaptureRefusal::Observation, $this->capture());
        self::assertInstanceOf(AnalysisObservation::class, $this->capture(entries: 10000));
    }

    #[Test]
    #[TestWith(['--suppress-path'])]
    #[TestWith(['--suppress-namespace'])]
    public function itChargesRepeatedCliSpellingsByBytes(string $option): void
    {
        $value = 'exact:' . str_repeat('A', 2000);
        self::assertInstanceOf(AnalysisObservation::class, $this->capture([$option => [$value]], bytes: 50000));
        self::assertSame(CaptureRefusal::Observation, $this->capture([$option => array_fill(0, 30, $value)], bytes: 50000));
    }

    /** @param array<string, list<string>> $options */
    private function capture(array $options = [], int $entries = 500, int $bytes = 10000000): AnalysisObservation|CaptureRefusal
    {
        $invocation = null;
        $limits = new InstallLimits($entries, $bytes, 1000000);
        $fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . '/src')],
            [
                'only_rules' => ['architecture.layer-violation'],
                'exclude' => [['exact' => 'src/Excluded.php']],
                'suppress_namespaces' => [['exact' => 'Removed1']],
                'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
            ],
            static function (ContainerBuilder $container): void {
                $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
            },
            static function (ContainerBuilder $container, ArrayInput $input) use (&$invocation, $limits): void {
                $analysis = $container->get(SnapshotAnalysis::class);
                self::assertInstanceOf(SnapshotAnalysis::class, $analysis);
                $invocation = $analysis->open($input, $limits);
            },
            $options,
        );
        try {
            self::assertInstanceOf(CaptureInvocation::class, $invocation);
            $pair = $invocation->analyze($fixture->prepared()->runConfiguration, MetricRequirement::Required);
            self::assertIsArray($pair);
            self::assertTrue($pair[0]->measured->isComplete());
            self::assertSame(1, $pair[0]->measured->coverage->analyzedFilesCount());
            if ($pair[1] instanceof CaptureRefusal) {
                self::assertSame(CaptureRefusal::Observation, $pair[1]);
            }

            return $pair[1];
        } finally {
            $fixture->close();
        }
    }
}
