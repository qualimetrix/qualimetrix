<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Observation\Roster\ScopeAdmission;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedOptions;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\ScopeBudget;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeRequest;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CaptureInvocation::class)]
#[CoversClass(ScopeBudget::class)]
#[CoversClass(ObservedConfiguration::class)]
#[CoversClass(ObservedOptions::class)]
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
    public function itCapturesOneAnswerForABroadLimitAcrossManyDevelopmentRoots(): void
    {
        $prefixes = [];
        for ($i = 0; $i < 300; ++$i) {
            $prefixes["App\\Dev$i\\"] = 'dev/';
        }
        mkdir($this->root . '/dev');
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => $prefixes],
        ], \JSON_THROW_ON_ERROR));
        $capture = $this->capture(entries: 500_000, bytes: 100_000_000, configuredNamespaces: [], policy: [
            'only_rules' => ['coupling.ce'],
            'rules' => ['coupling.ce' => ['namespace' => ['selection' => 'all', 'limits' => ['subtree:App' => ['warning' => 3, 'error' => 4]]]]],
        ]);
        self::assertInstanceOf(AnalysisObservation::class, $capture);
        self::assertSame(['declared' => true, 'available' => ['App' => false]], $capture->roster->scope->namespaceHeads);
    }

    #[Test]
    public function itChargesOneEntryAndTheHeadAndAnswerBytesForEachCapturedHead(): void
    {
        $files = new DiscoveredProjectFiles([], [], [], [], [], new ScopeFacts([], [], [], false), CandidateSelection::unavailable(0));
        $facts = new SelectionFacts(AbsolutePath::fromString($this->root), [], null, [], $files);
        $scope = new ProjectScopeJudgement(namespaceHeads: ['declared' => true, 'available' => ['App' => true, 'Lib' => false]]);
        // The beyond-root slot costs one further entry, with zero bytes here.
        self::assertTrue((new ScopeAdmission(new ObservationBudget(3, 8)))->fits($facts, $scope));
        self::assertFalse((new ScopeAdmission(new ObservationBudget(2, 8)))->fits($facts, $scope));
        self::assertFalse((new ScopeAdmission(new ObservationBudget(3, 7)))->fits($facts, $scope));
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
        file_put_contents($this->root . '/src/A.php', '<?php class A {}');
        $file = $this->root . '/src/Excluded.php';
        $bytes = 1_000_000;
        $segments = 100;
        $short = implode('\\', array_fill(0, $segments, 'A'));
        file_put_contents($file, "<?php namespace $short; class X {}");
        $control = $this->capture(entries: 100_000, bytes: $bytes);
        self::assertInstanceOf(AnalysisObservation::class, $control);
        self::assertCount($segments, iterator_to_array($control->roster->scope->removedCode()->recordedNames()));

        $long = implode('\\', array_fill(0, $segments, str_repeat('A', 255)));
        file_put_contents($file, "<?php namespace $long; class X {}");
        $funded = $this->capture(entries: 100_000);
        self::assertInstanceOf(AnalysisObservation::class, $funded);
        $prefixes = iterator_to_array($funded->roster->scope->removedCode()->recordedNames());
        self::assertCount($segments, $prefixes);
        self::assertGreaterThan($bytes, array_sum(array_map('strlen', $prefixes)));
        self::assertSame(CaptureRefusal::Observation, $this->capture(entries: 100_000, bytes: $bytes));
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
        self::assertInstanceOf(AnalysisObservation::class, $this->capture(entries: 500_000, bytes: 100_000_000));
    }

    #[Test]
    public function itStopsReadingCliValuesAtTheFirstUnadmittedEntry(): void
    {
        $input = self::createStub(InputInterface::class);
        $input->method('hasOption')->willReturnCallback(static fn(string $name): bool => $name !== 'report');
        $input->method('getOption')->willReturnMap([
            ['suppress-path', 42],
            ['suppress-namespace', ['invalid-selector', false]],
        ]);
        // Reading the tail would throw on spelling. Exercise CLI admission independently of the digest.
        self::assertNull(ObservedOptions::capture($input, 1, 100));
        self::assertNull(ObservedOptions::capture($input, 3, 2));
    }

    #[Test]
    public function itDefersNamespaceRefusalUntilIdentityAndDeclinesInvalidEmbeddedSpellingAtBind(): void
    {
        $root = AbsolutePath::fromString($this->root);
        $fixture = PreparedAnalysis::start($root, [$root], ['only_rules' => ['architecture.layer-violation']]);
        try {
            $run = $fixture->prepared()->runConfiguration;
            $document = new ConfigurationDocument([], $root);
            $policy = self::createStub(ResolvedArchitecturePolicyInterface::class);
            foreach (['report' => false, 'suppress-path' => [false], 'suppress-namespace' => 'invalid-selector'] as $option => $value) {
                $input = self::createStub(InputInterface::class);
                $input->method('hasOption')->willReturnCallback(static fn(string $name): bool => $name === $option);
                $input->method('getOption')->willReturn($value);
                $configuration = new ObservedConfiguration($input, 100, 1000);
                $configuration->reset();
                $configuration->bind($document, $run, $input, $policy, static fn() => null, static fn(): bool => true);
                self::assertSame($option !== 'suppress-namespace', $configuration->unavailable());
                self::assertNull($configuration->identity($run));
                self::assertTrue($configuration->unavailable());
            }
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    public function itRequiresExactlyOneConfirmationFromTheBoundCheckWithoutGit(): void
    {
        $root = AbsolutePath::fromString($this->root);
        $fixture = PreparedAnalysis::start($root, [$root], ['only_rules' => ['architecture.layer-violation']]);
        try {
            $run = $fixture->prepared()->runConfiguration;
            $input = self::createStub(InputInterface::class);
            $document = new ConfigurationDocument([], $root);
            $policy = self::createStub(ResolvedArchitecturePolicyInterface::class);
            foreach (['missing', 'duplicate', 'foreign input', 'foreign run', 'git', 'second request'] as $case) {
                $configuration = new ObservedConfiguration($input, 100, 1000);
                $configuration->reset();
                $configuration->bind($document, $run, $input, $policy, static fn() => null, static fn(): bool => true);
                self::assertNotNull($configuration->identity($run));
                $confirm = $configuration->requestProjectionConfirmation($case === 'foreign run' ? clone $run : $run);
                if ($case === 'second request') {
                    $confirm = $configuration->requestProjectionConfirmation($run);
                }
                if ($case !== 'missing') {
                    $git = $case === 'git' ? new GitScopeRequest('staged', $root, true, []) : null;
                    $confirm($case === 'foreign input' ? self::createStub(InputInterface::class) : $input, [], [], $git, null);
                }
                if ($case === 'duplicate') {
                    self::assertNotNull($configuration->identity($run));
                    $confirm($input, [], [], null, null);
                }
                self::assertNull($configuration->identity($run), $case);
                self::assertFalse($configuration->unavailable(), $case);
            }
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    public function itReservesEachDirectDecodeOnceAfterRetainingAllSpellings(): void
    {
        $root = AbsolutePath::fromString($this->root);
        $fixture = PreparedAnalysis::start($root, [$root], ['only_rules' => ['architecture.layer-violation']]);
        try {
            $run = $fixture->prepared()->runConfiguration;
            $document = new ConfigurationDocument([], $root);
            $policy = self::createStub(ResolvedArchitecturePolicyInterface::class);
            $value = 'regex:' . str_repeat('A', 2000);
            $input = self::createStub(InputInterface::class);
            $input->method('hasOption')->willReturnCallback(static fn(string $name): bool => $name === 'suppress-namespace');
            $input->method('getOption')->willReturn([$value, $value]);
            $bytes = 2 * (11 * \strlen($value) + 512);
            $options = ObservedOptions::capture($input, 2, $bytes);
            self::assertNotNull($options);
            self::assertFalse($options->confirms([], [$value, $value], 'exact:Foreign'));
            self::assertFalse($options->confirms([], [1 => $value, 2 => $value], null));
            foreach ([$bytes - 1, $bytes] as $limit) {
                $configuration = new ObservedConfiguration($input, 100, $limit);
                $configuration->reset();
                $configuration->bind($document, $run, $input, $policy, static fn() => null, static fn(): bool => true);
                self::assertFalse($configuration->unavailable());
                $identity = $configuration->identity($run);
                self::assertSame($limit === $bytes, $identity !== null);
                self::assertSame($limit < $bytes, $configuration->unavailable());
                self::assertSame($identity, $configuration->identity($run));
            }

            $confirmed = new ObservedConfiguration($input, 100, $bytes);
            $confirmed->reset();
            $confirmed->bind($document, $run, $input, $policy, static fn() => null, static fn(): bool => true);
            self::assertNotNull($confirmed->identity($run));
            $confirmed->requestProjectionConfirmation($run)($input, [], [$value, $value], null, $value);
            self::assertNull($confirmed->identity($run));
            self::assertFalse($confirmed->unavailable());
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    public function itDeclinesUnfundedMalformedSelectorsBeforeFormattingARefusal(): void
    {
        $input = self::createStub(InputInterface::class);
        $input->method('hasOption')->willReturnCallback(static fn(string $name): bool => $name === 'suppress-namespace');
        $input->method('getOption')->willReturn([str_repeat('A', 100_000)]);
        $options = ObservedOptions::capture($input, 2, 100_000);
        self::assertNotNull($options);
        self::assertNull($options->hasLiteralNamespace());
    }

    #[Test]
    public function itChargesOnlyTheDecodesNeededToFindTheFirstLiteral(): void
    {
        $input = self::createStub(InputInterface::class);
        $input->method('hasOption')->willReturnCallback(static fn(string $name): bool => $name === 'suppress-namespace');
        $input->method('getOption')->willReturn(['subtree:+++', 'bad-name']);
        foreach ([2, 3] as $entries) {
            $options = ObservedOptions::capture($input, $entries, 1000);
            self::assertNotNull($options);
            self::assertSame($entries === 3 ? true : null, $options->hasLiteralNamespace());
        }
    }

    #[Test]
    public function itDeclinesAnEffectiveRunMissingTheLiteralNamespaceFlagBeforeAnalysis(): void
    {
        self::assertSame(CaptureRefusal::Configuration, $this->capture(
            ['--suppress-namespace' => ['exact:Added']],
            early: true,
            configuredNamespaces: [],
        ));
    }

    #[Test]
    #[TestWith(['--suppress-path'])]
    #[TestWith(['--suppress-namespace'])]
    public function itChargesRepeatedCliSpellingsByBytesAndEntries(string $option): void
    {
        $values = array_fill(0, 30, 'exact:' . str_repeat('A', 2000));
        $input = self::createStub(InputInterface::class);
        $input->method('hasOption')->willReturnCallback(static fn(string $name): bool => '--' . $name === $option);
        $input->method('getOption')->willReturn($values);
        $entries = \count($values);
        $bytes = array_sum(array_map('strlen', $values));
        self::assertNull(ObservedOptions::capture($input, $entries, $bytes - 1));
        self::assertNull(ObservedOptions::capture($input, $entries - 1, $bytes));
        $accepted = ObservedOptions::capture($input, $entries, $bytes);
        self::assertNotNull($accepted);
        self::assertSame($values, $accepted->suppressions[$option === '--suppress-path' ? 'paths' : 'namespaces']);
    }

    #[Test]
    #[TestWith(['--suppress-path'])]
    #[TestWith(['--suppress-namespace'])]
    public function itDeclinesExcessCliSpellingsBeforeAnalysis(string $option): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php class A {}');
        $value = 'exact:' . str_repeat('A', 2000);
        $options = [$option => array_fill(0, 30, $value)];
        self::assertInstanceOf(AnalysisObservation::class, $this->capture($options, entries: 100_000));
        self::assertSame(CaptureRefusal::Observation, $this->capture($options, entries: 100_000, bytes: 50_000, early: true));
        self::assertSame(CaptureRefusal::Observation, $this->capture([$option => array_fill(0, 501, $value)], early: true));
    }

    /**
     * @param array<string, list<string>> $options
     * @param list<array{exact: string}> $configuredNamespaces
     * @param array<string, mixed> $policy
     */
    private function capture(array $options = [], int $entries = 500, int $bytes = 10000000, bool $early = false, array $configuredNamespaces = [['exact' => 'Removed1']], array $policy = []): AnalysisObservation|CaptureRefusal
    {
        $invocation = null;
        $limits = new InstallLimits($entries, $bytes, 1000000);
        $fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . '/src')],
            $policy + [
                'only_rules' => ['architecture.layer-violation'],
                'exclude' => [['exact' => 'src/Excluded.php']],
                'suppress_namespaces' => $configuredNamespaces,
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
            if ($early) {
                self::assertInstanceOf(CaptureRefusal::class, $pair);

                return $pair;
            }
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
