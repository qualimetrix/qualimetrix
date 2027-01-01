<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Run\Collection\CollectionObservation;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Analysis\Run\Contract\Configuration\AuthoredExclude;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\EntryInspectorInterface;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\AssignmentBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\AssignmentInputs;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidatePasses;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Discovery\Scope\ClassmapOmissions;
use Qualimetrix\Analysis\Run\Discovery\Scope\DirectionCoverage;
use Qualimetrix\Analysis\Run\Observation\RootCheck;
use Qualimetrix\Analysis\Run\Preparation\AssignmentVerification;
use Qualimetrix\Analysis\Run\Preparation\CollectionRequests;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Analysis\Run\Source\Header\HeaderClassifierInterface;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use ReflectionMethod;
use ReflectionProperty;
use SplFileInfo;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(AssignmentInputs::class)]
#[CoversClass(AssignmentBudget::class)]
#[CoversClass(CandidatePasses::class)]
#[CoversClass(AssignmentVerification::class)]
#[CoversClass(DirectionCoverage::class)]
#[CoversClass(ClassmapOmissions::class)]
final class AssignmentInputsTest extends TestCase
{
    private AbsolutePath $root;
    private string $base;
    private string $invoice;
    private RootCheck $roots;
    private CollectionRequests $requests;
    private DiscoveryResult $discovery;
    private RequiredRootEvidence $evidence;
    private stdClass $binding;
    private ?FileProcessingResult $previousBase = null;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-support-' . bin2hex(random_bytes(6));
        mkdir($directory . '/required', 0o700, true);
        mkdir($directory . '/other');
        $this->root = AbsolutePath::fromString($directory)->canonicalize();
        $this->base = $this->root->value() . '/other/Base.php';
        $this->invoice = $this->root->value() . '/required/Invoice.php';
        file_put_contents($this->base, '<?php class Base {}');
        file_put_contents($this->invoice, '<?php class Invoice extends Base {}');
        $this->binding = new stdClass();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root->value());
    }

    /** @param list<string> $paths */
    private function start(
        GeneratedFilePolicy $policy,
        ?InventoryBudget $budget = null,
        array $paths = ['other', 'required'],
        ?int $headerEntries = null,
        ?int $requestEntries = null,
        GeneratedFileFilterInterface $filter = new GeneratedFileFilter(),
        bool $direction = false,
        ?string $exclude = null,
        EntryInspectorInterface $inspector = new EntryInspector(),
    ): void {
        $architecture = $this->createMock(LayerPolicyPreparationInterface::class);
        $architecture->expects(self::once())->method('finishRequiredRoots')->willReturnCallback(function (object $binding, RequiredRootEvidence $evidence): void {
            self::assertSame($this->binding, $binding);
            $this->evidence = $evidence;
        });
        $roots = new RootCheck($architecture, ['required'], $policy, $this->root);
        $this->roots = $roots;
        $passes = $roots->observeAssignments($budget ?? new InventoryBudget(), $headerEntries, $requestEntries);
        if ($direction) {
            $passes->observeDirections();
        }
        $this->requests = new CollectionRequests($roots);
        $provider = $this->requests->discovery(new ProjectFiles(new ProjectWalk($inspector), $filter));
        $inputs = array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->root->value() . '/' . $path), $paths);
        $reader = new ComposerManifestReader();
        $scope = !$direction
            ? new ProjectScopeMeasurement(new ProjectScopeUniverse($this->root, true, [], [], [], true, [], $reader->read($this->root)), $inputs, ProjectScopeState::Covered, [])
            : (new ProjectScopeCoverage($reader))->measure($this->root, $inputs, AutoloadDevPolicy::Exclude, PathsAuthorship::Authored);
        $selectors = $exclude === null ? [] : [new AuthoredExclude(
            new PathPattern(new SelectorDefinition(SelectorKind::Exact, $exclude)),
            [ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml')],
        )];
        $run = new RunConfiguration([], $this->root, $policy, $scope, $selectors, AutoloadDevPolicy::Exclude);
        $files = $provider->discover($run);
        $scope = $scope->withDiscoveredFiles($files);
        $files = $files->withoutReplay();
        $published = [];
        foreach ($files->eligibleFiles as $file) {
            $published[$file->getPathname()] = SourceReader::publishedPath($file, $this->root);
        }
        $this->discovery = DiscoveryResult::fromDiscovery($run, $scope, $files, array_values($published), $published);
        $this->requests->selected($this->discovery);
    }

    #[Test]
    #[TestWith(['{"classmap":["other"]}'])]
    #[TestWith(['{"classmap":["other/Base.php"]}'])]
    #[TestWith(['{"files":["other/Base.php"]}'])]
    #[TestWith(['{"psr-0":{"Unrelated":"other/"}}'])]
    #[TestWith(['{"psr-4":{"Unrelated\\\\":"other/"}}'])]
    public function itRequiresRunVisitsForEachDevelopmentPopulation(string $development): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload":{"psr-4":{"":"required"}},"autoload-dev":' . $development . '}');
        foreach ([['required'], ['other', 'required']] as $paths) {
            $this->start(GeneratedFilePolicy::Include, paths: $paths, direction: true);
            $scope = $this->finish($this->collect())->directionScope;
            self::assertNotNull($scope);
            self::assertSame(\count($paths) === 2, $scope->problem === null);
            self::assertSame(\count($paths) === 2, $scope->omissions === []);
            self::assertCount(\count($paths), $scope->verifiedFiles);
        }
    }

    #[Test]
    #[TestWith(['{"autoload":{"classmap":["other"]}}', false])]
    #[TestWith(['{"autoload-dev":{"classmap":["missing/child"]}}', true])]
    #[TestWith(['{"autoload-dev":{"files":["boot.inc"]}}', false])]
    #[TestWith(['{"autoload-dev":{"files":["missing-link"]}}', false])]
    #[TestWith(['{"autoload-dev":{"files":["required"]}}', false])]
    #[TestWith(['{"autoload-dev":{"psr-0":{"X":"required/Invoice.php"}}}', false])]
    #[TestWith(['{"autoload-dev":{"classmap":["other/*"]}}', false])]
    #[TestWith(['{"autoload-dev":{"classmap":[1]}}', false])]
    #[TestWith(['{"autoload-dev":{"classmap":["alias"]}}', true])]
    public function itSeparatesOutsideProbesDamagedTargetsAndConfirmedAbsence(string $manifest, bool $covered): void
    {
        $root = $this->root->value();
        $records = json_decode($manifest, true, flags: \JSON_THROW_ON_ERROR);
        $records['autoload']['psr-4'] = ['' => 'required'];
        file_put_contents($root . '/composer.json', json_encode($records, \JSON_THROW_ON_ERROR));
        file_put_contents($root . '/boot.inc', '<?php class Boot {}');
        symlink('required', $root . '/alias');
        symlink('absent', $root . '/missing-link');
        $this->start(GeneratedFilePolicy::Include, paths: ['required'], direction: true);
        $scope = $this->finish($this->collect())->directionScope;
        self::assertNotNull($scope);
        self::assertSame($covered, $scope->problem === null, $scope->problem ?? '');
        self::assertSame(['required/Invoice.php' => true], $scope->verifiedFiles);
    }

    #[Test]
    #[TestWith([null, 10, 'unavailable or incomplete'])]
    #[TestWith(['{', 10, 'unavailable or incomplete'])]
    #[TestWith(['{"autoload":{"psr-4":{"X":1}}}', 10, 'unavailable or incomplete'])]
    #[TestWith(['{"autoload":{"psr-4":{"X":["missing","required"]}}}', 1, 'target limit reached'])]
    #[TestWith(['{"autoload":{"psr-4":{"X":"unresolved*"}}}', 10, 'could not be resolved'])]
    public function itDoesNotDiagnoseAnAbsentNamespaceMapFromIncompleteEvidence(?string $manifest, int $entries, string $reason): void
    {
        if ($manifest !== null) {
            file_put_contents($this->root->value() . '/composer.json', $manifest);
        }
        $facts = (new ComposerManifestReader())->read($this->root);
        $universe = new ProjectScopeUniverse($this->root, true, [], [], [], $facts->psr4Roots() !== [], [], $facts);
        $budget = new InventoryBudget(entries: $entries);
        $coverage = new DirectionCoverage($budget->admit(...));
        $coverage->begin(AutoloadDevPolicy::Exclude);
        $coverage->observe($universe, []);
        $coverage->complete(0, 0);

        self::assertStringContainsString($reason, $coverage->problem ?? '');
        self::assertSame([$coverage->problem], $coverage->omissions);
    }

    #[Test]
    public function itReportsTheMissingProofMapAlongsideAnIndependentDirectoryGap(): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload":{"classmap":["other"],"psr-4":{"X":"absent"}}}');
        $this->start(GeneratedFilePolicy::Include, paths: ['required'], direction: true);
        $scope = $this->finish($this->collect())->directionScope;
        self::assertNotNull($scope);
        self::assertStringContainsString('classmap directory was not scanned', $scope->problem ?? '');
        self::assertStringContainsString('applicable PSR-4', implode(' ', $scope->omissions));
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith(['other'])]
    public function itCannotCloseAClassmapContainingAnUnparsedSource(?string $exclude): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload-dev":{"classmap":["other"]}}');
        mkdir(\dirname($this->base) . '/nested');
        file_put_contents(\dirname($this->base) . '/nested/boot.inc', '<?php class Boot {}');
        $this->start(GeneratedFilePolicy::Include, direction: true, exclude: $exclude);
        $scope = $this->finish($this->collect())->directionScope;
        self::assertNotNull($scope);
        self::assertStringContainsString('autoload-dev classmap', $scope->problem ?? '');
        self::assertArrayHasKey('required/Invoice.php', $scope->verifiedFiles);
    }

    #[Test]
    #[TestWith(['vendor', 'classmap'])]
    #[TestWith(['node_modules', 'classmap'])]
    #[TestWith(['.git', 'classmap'])]
    #[TestWith(['vendor', 'psr-4'])]
    #[TestWith(['node_modules', 'psr-0'])]
    #[TestWith(['.git', 'psr-4'])]
    public function itTracksOnlyOverlappingAutoloadFloorsWithoutListingThem(string $directory, string $kind): void
    {
        $root = $this->root->value();
        $blocked = "$root/other/nested/$directory";
        mkdir($blocked, 0o700, true);
        file_put_contents("$blocked/Hidden.php", '<?php class Hidden {}');
        symlink('other', "$root/alias");
        foreach (['required', 'alias', 'other/nested'] as $map) {
            $locations = $kind === 'classmap' ? [$map] : ['Dev\\' => $map];
            file_put_contents("$root/composer.json", json_encode(['autoload' => ['psr-4' => ['' => 'required']], 'autoload-dev' => [$kind => $locations]], \JSON_THROW_ON_ERROR));
            foreach ([false, true] as $enabled) {
                $native = new EntryInspector();
                $spy = self::createStub(EntryInspectorInterface::class);
                $spy->method('inspect')->willReturnCallback($native->inspect(...));
                $spy->method('list')->willReturnCallback(static function (string $path) use ($blocked, $native): ?array {
                    self::assertNotSame($blocked, realpath($path));
                    return $native->list($path);
                });
                $this->start(GeneratedFilePolicy::Include, direction: $enabled, inspector: $spy);
                $evidence = $this->finish($this->collect());
                self::assertNull($evidence->supportProblem);
                self::assertSame([], $this->discovery->skippedFailures);
                if (!$enabled) {
                    self::assertNull($evidence->directionScope);
                    continue;
                }
                $scope = $evidence->directionScope;
                self::assertNotNull($scope);
                self::assertSame($map === 'required', $scope->problem === null);
                self::assertSame($map === 'required', $scope->omissions === []);
                if ($map !== 'required') {
                    self::assertStringContainsString('autoload-dev ' . $kind, $scope->problem ?? '');
                }
                self::assertArrayHasKey('other/Base.php', $scope->verifiedFiles);
            }
        }
    }

    #[Test]
    #[TestWith(['psr-4', 'other/nested/Only.inc'])]
    #[TestWith(['psr-0', 'other/nested'])]
    public function itAttributesAnExcludedOptimizedSourceOnlyToTheEnclosingMap(string $kind, string $exclude): void
    {
        $root = $this->root->value();
        mkdir("$root/other/nested");
        file_put_contents("$root/target.inc", '<?php class Hidden {}');
        symlink('../../target.inc', "$root/other/nested/Only.inc");
        foreach (['required', 'other'] as $map) {
            $records = ['autoload' => ['psr-4' => ['' => 'required']], 'autoload-dev' => [$kind => ['Dev\\' => $map]]];
            file_put_contents("$root/composer.json", json_encode($records, \JSON_THROW_ON_ERROR));
            $this->start(GeneratedFilePolicy::Include, direction: true, exclude: $exclude);
            $scope = $this->finish($this->collect())->directionScope;
            self::assertNotNull($scope);
            self::assertSame($map === 'required', $scope->problem === null);
            self::assertArrayHasKey('other/Base.php', $scope->verifiedFiles);
        }
    }

    #[Test]
    #[TestWith(['Sole.inc', null, true])]
    #[TestWith(['Sole.inc', 'other/nested/Sole.inc', true])]
    #[TestWith(['Sole.HH', 'other/nested', true])]
    #[TestWith(['Sole.PHP', 'other', true])]
    #[TestWith(['Sole.txt', null, false])]
    public function itChecksTheLinkNameInsideTheClassmapEvenWhenRemoved(string $file, ?string $exclude, bool $gap): void
    {
        $root = $this->root->value();
        file_put_contents("$root/composer.json", '{"autoload":{"psr-4":{"":"required"}},"autoload-dev":{"classmap":["other/"]}}');
        mkdir("$root/other/nested");
        file_put_contents("$root/target.inc", '<?php class Hidden {}');
        symlink('../../target.inc', "$root/other/nested/$file");
        $this->start(GeneratedFilePolicy::Exclude, direction: true, exclude: $exclude);
        $evidence = $this->finish($this->collect());
        self::assertNull($evidence->supportProblem);
        self::assertNotNull($evidence->directionScope);
        self::assertSame($gap, $evidence->directionScope->problem !== null);
        self::assertSame([], $this->discovery->skippedFailures);
    }

    #[Test]
    #[TestWith(['other/nested'])]
    #[TestWith(['other'])]
    public function itCannotBindAnExcludedDirectoryLinkByItsTargetAlone(string $exclude): void
    {
        $root = $this->root->value();
        file_put_contents("$root/composer.json", '{"autoload-dev":{"classmap":["other/"]}}');
        mkdir("$root/hidden");
        file_put_contents("$root/hidden/Sole.inc", '<?php class Hidden {}');
        symlink('../hidden', "$root/other/nested");
        $this->start(GeneratedFilePolicy::Include, direction: true, exclude: $exclude);
        $scope = $this->finish($this->collect())->directionScope;
        self::assertNotNull($scope);
        self::assertStringContainsString('autoload-dev classmap', $scope->problem ?? '');
    }

    #[Test]
    public function itChargesEachOmittedAncestorOnceAndRefusesIncompleteIndexes(): void
    {
        $root = $this->root->value();
        $parent = "$root/other";
        $entries = 0;
        $bytes = 0;
        for ($path = $parent; ; $path = \dirname($path)) {
            ++$entries;
            $bytes += \strlen($path) + 1;
            if ($path === \dirname($path)) {
                break;
            }
        }
        foreach ([[$entries, $bytes], [$entries - 1, $bytes], [$entries, $bytes - 1]] as [$count, $length]) {
            $budget = new InventoryBudget(entries: $count, bytes: $length);
            $omissions = new ClassmapOmissions($budget->admit(...));
            $omissions->ignored(AbsolutePath::fromString("$parent/link.inc"));
            $omissions->pruned($parent);
            self::assertNotNull($omissions->problem($parent));
            self::assertSame($count === $entries && $length === $bytes, $omissions->problem("$root/required") === null);
        }
    }

    #[Test]
    public function itCannotCertifySourcesWithoutDiscoverySupport(): void
    {
        $policy = $this->createMock(LayerPolicyPreparationInterface::class);
        $policy->expects(self::once())->method('finishRequiredRoots')->willReturnCallback(function (object $binding, RequiredRootEvidence $evidence): void {
            self::assertSame($this->binding, $binding);
            self::assertNotNull($evidence->supportProblem);
            self::assertNotNull($evidence->directionScope);
            self::assertNotNull($evidence->directionScope->problem);
            self::assertSame([], $evidence->directionScope->verifiedFiles);
        });
        $check = new RootCheck($policy, ['required'], GeneratedFilePolicy::Include, $this->root);
        $check->observeAssignments()->observeDirections();
        $requests = new CollectionRequests($check);
        $requests->accept($this->binding, []);
        $requests->finish(new AnalysisCoverage([RelativePath::fromString('other/Base.php')], [], []));
    }

    #[Test]
    public function itWithholdsEveryDirectionSourceOnGlobalRouteRefusal(): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload":{"classmap":["required","other"]}}');
        $this->start(GeneratedFilePolicy::Include, new InventoryBudget(entries: 1), direction: true);
        $evidence = $this->finish($this->collect());
        self::assertNotNull($evidence->supportProblem);
        self::assertNotNull($evidence->directionScope);
        self::assertSame([], $evidence->directionScope->verifiedFiles);
    }

    #[Test]
    public function itCertifiesOnlyAcceptedDirectionSourcesAfterRetry(): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload":{"classmap":["required","other"]}}');
        $this->start(GeneratedFilePolicy::Include, direction: true);
        $this->requests->accept(new stdClass(), $this->collect());
        $this->requests->reject('rejected.php');
        $scope = $this->finish($this->collect(true))->directionScope;
        self::assertNotNull($scope);
        self::assertSame(['required/Invoice.php' => true], $scope->verifiedFiles);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith(['other'])]
    public function itSurveysRemovedCodeForDirectionsAlone(?string $exclude): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload":{"psr-4":{"":"required"},"classmap":["other"]}}');
        file_put_contents($this->base, "<?php\n// @generated\nnamespace Removed;\nclass Base {}");
        $this->start(GeneratedFilePolicy::Exclude, direction: true, exclude: $exclude);
        $removed = $this->discovery->measuredScope->judgement()->removedCode();
        self::assertTrue($removed->isKnown());
        self::assertTrue($removed->mayDeclare('Removed'));
        $scope = $this->finish($this->collect())->directionScope;
        self::assertNotNull($scope);
        self::assertNull($scope->problem);
        self::assertNotEmpty($scope->omissions);
        self::assertSame(['required/Invoice.php' => true], $scope->verifiedFiles);
    }

    #[Test]
    #[TestWith(['A.php'])]
    #[TestWith(['Z.php'])]
    public function itPreservesIndependentSitesAcrossLocalFailuresInEitherOrder(string $file): void
    {
        file_put_contents($this->root->value() . '/composer.json', '{"autoload":{"classmap":["required","other"]}}');
        file_put_contents(\dirname($this->base) . '/' . $file, '<?php class Independent {}');
        foreach (['parser', 'late', 'missing'] as $fault) {
            file_put_contents($this->base, '<?php class Base {}');
            $this->start(GeneratedFilePolicy::Exclude, direction: true);
            $answers = $this->collect($fault === 'parser');
            if ($fault === 'late') {
                file_put_contents($this->base, '<?php class Changed {}');
            } elseif ($fault === 'missing') {
                unset($answers[$this->base]);
            }
            $evidence = $this->finish($answers);
            self::assertNotNull($evidence->supportProblem);
            self::assertNotNull($evidence->directionScope);
            self::assertEquals(['required/Invoice.php' => true, 'other/' . $file => true], $evidence->directionScope->verifiedFiles, $fault);
        }
    }

    /** @return array<string, SourceOutcome> */
    private function collect(bool $swap = false, bool $snapshot = false, bool $late = false): array
    {
        $files = $this->discovery->discoveredFiles->eligibleFiles;
        $attempt = new CollectionObservation($snapshot, $this->requests->requestedSources());
        $slots = $attempt->begin($files, $this->root);
        $results = [];
        foreach ($files as $file) {
            $input = $file->getPathname();
            $slot = $slots[$input] ?? null;
            if ($swap && $input === $this->base) {
                rename($input, $input . '.saved');
                file_put_contents($input, '<?php class Base implements Trusted {}');
            }
            $bytes = (new SourceReader())->read($file, $slot, $proof);
            if ($swap && $input === $this->base) {
                unlink($input);
                rename($input . '.saved', $input);
            }
            self::assertIsString($bytes);
            $nodes = (new PhpFileParser())->parseContent($file, $bytes);
            if ($input === $this->base) {
                self::assertInstanceOf(Class_::class, $nodes[0]);
                self::assertCount($swap ? 1 : 0, $nodes[0]->implements);
            }
            $result = FileProcessingResult::fromMeasurement(
                SourceReader::publishedPath($file, $this->root),
                new SuccessfulFileProcessing(new MetricBag(), []),
                CollectionMode::Full,
                new SourceRequest(slot: $slot),
                $bytes,
                $proof,
            );
            if ($input === $this->base) {
                if ($late) {
                    self::assertNotNull($this->previousBase);
                    $result = $this->previousBase;
                }
                $this->previousBase = $result;
            }
            $results[] = $result;
        }
        $attempt->finish($results);
        if ($snapshot) {
            self::assertNotNull($attempt->outcomes);
        }

        return $attempt->requestedOutcomes;
    }

    /** @param array<string, SourceOutcome> $answers */
    private function finish(array $answers, ?AnalysisCoverage $coverage = null): RequiredRootEvidence
    {
        $this->requests->accept($this->binding, $answers);
        $this->requests->finish($coverage ?? $this->discovery->coverage($this->discovery->eligiblePaths, [], []));
        self::assertSame(['required/Invoice.php' => 'analyzed'], $this->evidence->files);
        self::assertSame([], $this->evidence->gaps);
        self::assertNull($this->evidence->incomplete);

        return $this->evidence;
    }

    #[Test]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function itVerifiesTheActualAncestorReadEvenAfterRestoration(bool $swap, bool $snapshot): void
    {
        foreach (GeneratedFilePolicy::cases() as $policy) {
            $this->start($policy);
            $answers = $this->collect($swap, $snapshot);
            self::assertArrayHasKey($this->base, $answers);
            self::assertSame($swap, $answers[$this->base]->proof === null);
            self::assertSame($swap, $this->finish($answers)->supportProblem !== null);
        }
    }

    #[Test]
    public function itVerifiesOnlyTheAcceptedAttemptAndRejectsMissingProof(): void
    {
        foreach ([false, true] as $missing) {
            $this->start(GeneratedFilePolicy::Include);
            $previous = $this->collect(true);
            $this->requests->accept(new stdClass(), $previous);
            $this->requests->reject('rejected.php');
            $answers = $this->collect();
            self::assertNotSame($previous[$this->base]->slot->correlation, $answers[$this->base]->slot->correlation);
            if ($missing) {
                unset($answers[$this->base]);
            }
            $inputs = $this->roots->support;
            self::assertNotNull($inputs);
            $row = WeakReference::create($inputs->passes->winners['other/Base.php']);
            self::assertSame($missing, $this->finish($answers)->supportProblem !== null);
            if ($missing) {
                self::assertNull($row->get());
                self::assertSame([], $inputs->files);
                self::assertSame([], $inputs->delivered);
                self::assertSame([$this->invoice => true], $this->requests->requestedSources());
                self::assertStringContainsString('An analyzed source supporting assignment', $inputs->problem ?? '');
            }
        }
    }

    #[Test]
    public function itCannotAcceptAReplyFromTheRejectedAttempt(): void
    {
        $this->start(GeneratedFilePolicy::Include);
        $this->requests->accept(new stdClass(), $this->collect());
        $this->requests->reject('rejected.php');
        $answers = $this->collect(late: true);
        self::assertArrayNotHasKey($this->base, $answers);
        self::assertNotNull($this->finish($answers)->supportProblem);
    }

    #[Test]
    public function itChargesEachRetryAndEveryHeaderAndDigestBeforeReading(): void
    {
        $length = \strlen('<?php class Base {}');
        foreach (GeneratedFilePolicy::cases() as $policy) {
            $needed = ($length + 1) * ($policy === GeneratedFilePolicy::Include ? 1 : 2);
            foreach ([$needed - 1, $needed] as $available) {
                $this->start($policy, new InventoryBudget(rereadBytes: $available));
                self::assertSame($available < $needed, $this->finish($this->collect())->supportProblem !== null);
            }
        }
        $this->start(GeneratedFilePolicy::Include, requestEntries: 1);
        $first = $this->collect();
        self::assertArrayHasKey($this->base, $first);
        $this->requests->accept(new stdClass(), $first);
        $this->requests->reject('rejected.php');
        $retry = $this->collect();
        self::assertArrayNotHasKey($this->base, $retry);
        self::assertStringContainsString('Assignment input requests: entry limit', $this->finish($retry)->supportProblem ?? '');
    }

    #[Test]
    public function itChargesEachPassIndependentlyAndKeepsFullStorageCosts(): void
    {
        $work = new AssignmentBudget($this->root, new InventoryBudget(entries: 2));
        foreach ([$work->walk, $work->choice, $work->publication, $work->retention, $work->samples, $work->headers, $work->index, $work->requests] as $pass) {
            self::assertTrue($pass->admit($this->base, 'other/Base.php'));
            self::assertTrue($pass->admit($this->base, 'other/Base.php'));
            self::assertFalse($pass->admit($this->base, 'other/Base.php'));
            self::assertStringContainsString('entry limit', $pass->refusal ?? '');
        }
        $cost = 2048 + 4 * (\strlen($this->base) + 1);
        $work = new AssignmentBudget($this->root, new InventoryBudget(entries: 1, storageBytes: $cost));
        self::assertTrue($work->walk->admit('', $this->base));
        foreach ([$work->delivery, $work->final] as $pass) {
            self::assertTrue($pass->confirm($this->base, 'other/Base.php'));
            self::assertFalse($pass->confirm($this->base, 'other/Base.php'));
            self::assertStringContainsString('entry limit', $pass->refusal ?? '');
        }
        self::assertFalse($work->choice->admit('', $this->base));
        self::assertStringContainsString('memory reservation', $work->choice->refusal ?? '');
    }

    #[Test]
    public function itChecksProcessHeadroomEvenForNonRetainingConfirmations(): void
    {
        // Capture a ceiling below current usage without allocating any filler.
        $previous = ini_set('memory_limit', (string) (memory_get_usage(true) + 8_388_608));
        self::assertNotFalse($previous);
        try {
            $budget = new InventoryBudget();
        } finally {
            ini_set('memory_limit', $previous);
        }
        $work = new AssignmentBudget($this->root, $budget);
        foreach ([$work->delivery, $work->final] as $pass) {
            self::assertFalse($pass->confirm($this->base, 'other/Base.php'));
            self::assertStringContainsString('memory headroom limit', $pass->refusal ?? '');
        }
    }

    #[Test]
    public function itDiscountsOnlyTheLiteralVerifiedProjectDirectoryForWork(): void
    {
        $long = $this->root->value() . '/' . str_repeat('x', 180);
        mkdir($long);
        $alias = $this->root->value() . '/alias';
        symlink($long, $alias);
        $unverified = new AssignmentBudget(AbsolutePath::fromString($alias), new InventoryBudget(bytes: 3));
        self::assertFalse($unverified->choice->admit("$alias/a", "$alias/a"));
        self::assertStringContainsString('path byte limit', $unverified->choice->refusal ?? '');
        foreach ([$this->root->value(), $long] as $root) {
            $project = AbsolutePath::fromString($root);
            foreach (["$root/a" => 1, "$root-sibling/a" => 0, "$root/../a" => 0, '/outside/a' => 0, 'src/a' => 0] as $path => $relative) {
                $length = ($relative === 0 ? \strlen($path) : $relative) + 1 + \strlen('src/a');
                foreach ([$length, $length - 1] as $bytes) {
                    $work = new AssignmentBudget($project, new InventoryBudget(bytes: $bytes));
                    self::assertSame($bytes === $length, $work->index->admit($path, 'src/a'));
                    self::assertSame($bytes === $length, $work->delivery->confirm($path, 'src/a'));
                }
            }
            $work = new AssignmentBudget($project, new InventoryBudget(bytes: 3));
            self::assertTrue($work->choice->admit("$root/a", "$root/a"));
            self::assertFalse($work->choice->admit("$root/a", "$root/a"));
            self::assertFalse((new InventoryBudget(bytes: 3))->admit("$root/a", "$root/a"));
        }
    }

    #[Test]
    public function itNeverRenewsConfirmationAllowancesAndDropsLateEvidence(): void
    {
        foreach (['delivery', 'final'] as $stage) {
            $this->start(GeneratedFilePolicy::Exclude, new InventoryBudget(entries: 2));
            $inputs = $this->roots->support;
            self::assertNotNull($inputs);
            $this->roots->observeAssignments();
            self::assertSame($inputs, $this->roots->support);
            $row = WeakReference::create($inputs->passes->winners['other/Base.php']);
            $answers = $this->collect();
            if ($stage === 'delivery') {
                $this->requests->selected($this->discovery);
            } else {
                self::assertNull($inputs->finalProblem());
            }
            self::assertStringContainsString("Assignment $stage confirmation: entry limit", $this->finish($answers)->supportProblem ?? '');
            self::assertNull($row->get());
            self::assertNull($this->roots->classification('other/Base.php'));
            self::assertSame([], $inputs->delivered);
        }
    }

    #[Test]
    public function itIndexesOnlyAdditionalEligibleFilesForRetries(): void
    {
        $this->start(GeneratedFilePolicy::Include, paths: ['required'], requestEntries: 0);
        self::assertSame([], $this->roots->support?->delivered);
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame([$this->invoice => true], $this->requests->requestedSources());
        }
        self::assertNull($this->finish($this->collect())->supportProblem);

        $this->start(GeneratedFilePolicy::Exclude, headerEntries: 1, requestEntries: 1);
        self::assertSame(['other/Base.php' => $this->base], $this->roots->support?->delivered);
        self::assertNull($this->finish($this->collect())->supportProblem);
    }

    #[Test]
    public function itChargesARejectedInputEvenWhenNoSlotRemains(): void
    {
        $this->start(GeneratedFilePolicy::Include, requestEntries: 2);
        $this->requests->accept(new stdClass(), $this->collect());
        $this->requests->reject('other/Base.php');
        $retry = $this->requests->requestedSources();
        self::assertArrayHasKey($this->base, $retry);
        $attempt = new CollectionObservation(false, $retry);
        $remaining = array_values(array_filter(
            $this->discovery->discoveredFiles->eligibleFiles,
            fn(SplFileInfo $file): bool => $file->getPathname() !== $this->base,
        ));
        $slots = $attempt->begin($remaining, $this->root);
        self::assertNotNull($slots);
        self::assertSame([$this->invoice], array_keys($slots));
        self::assertSame([$this->invoice => true], $this->requests->requestedSources());
        self::assertStringContainsString('Assignment input requests: entry limit', $this->finish($this->collect())->supportProblem ?? '');
    }

    #[Test]
    #[TestWith([false, 'could not be verified'])]
    #[TestWith([true, 'could not be verified'])]
    #[TestWith([null, 'could not be read or classified'])]
    #[TestWith([null, 'Assignment header observations: entry limit', 0])]
    public function itStopsExtraRequestsAtTheFirstUnprovableCustomHeader(?bool $answer, string $reason, int $entries = 1): void
    {
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::exactly(2))->method('isGenerated')->willReturnCallback(
            fn(SplFileInfo $file): ?bool => $file->getPathname() === $this->base ? $answer : false,
        );
        $this->start(GeneratedFilePolicy::Exclude, headerEntries: $entries, filter: $filter);
        $files = $this->discovery->discoveredFiles;
        self::assertCount($answer === false ? 2 : 1, $files->eligibleFiles);
        self::assertCount($answer === true ? 1 : 0, $files->generatedExcludedFiles);
        self::assertCount($answer === null ? 1 : 0, $files->skippedEntries);
        $inputs = $this->roots->support;
        self::assertNotNull($inputs);
        self::assertStringContainsString($reason, $inputs->problem ?? '');
        self::assertSame([], $inputs->files);
        self::assertSame([], $inputs->passes->winners);
        self::assertSame([$this->invoice => true], $this->requests->requestedSources());
        $this->requests->reject('other/Base.php');
        $answers = $this->collect();
        self::assertSame([$this->invoice], array_keys($answers));
        $this->requests->accept($this->binding, $answers);
        $this->requests->finish($this->discovery->coverage($this->discovery->eligiblePaths, [], []));
        self::assertSame($inputs->problem, $this->evidence->supportProblem);
        self::assertArrayHasKey('required/Invoice.php', $this->evidence->gaps);
    }

    #[Test]
    public function itDoesNotAskACustomFilterForHeadersUnderInclude(): void
    {
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::never())->method('isGenerated');
        $this->start(GeneratedFilePolicy::Include, headerEntries: 0, filter: $filter);
        $answers = $this->collect();
        self::assertArrayHasKey($this->base, $answers);
        self::assertNull($this->finish($answers)->supportProblem);
    }

    #[Test]
    public function itStopsOnARepeatedHeaderEvenWithSufficientQuota(): void
    {
        $this->start(GeneratedFilePolicy::Exclude, headerEntries: 2);
        $headers = (new ReflectionProperty(RootCheck::class, 'headers'))->getValue($this->roots);
        self::assertInstanceOf(RequiredHeaders::class, $headers);
        $first = $this->collect();
        self::assertArrayHasKey($this->base, $first);
        $this->requests->reject('rejected.php');
        self::assertFalse($headers->isGenerated(new SplFileInfo($this->base), 'other/Base.php'));
        $inputs = $this->roots->support;
        self::assertNotNull($inputs);
        self::assertStringContainsString('could not be verified', $inputs->problem ?? '');
        self::assertSame([], $inputs->files);
        self::assertSame([], $inputs->passes->winners);
        self::assertSame([$this->invoice => true], $this->requests->requestedSources());
        self::assertSame($inputs->problem, $this->finish($this->collect())->supportProblem);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itDiscardsAnUnstableHeaderWithoutReclassifyingItsBytes(bool $classification): void
    {
        $this->start(GeneratedFilePolicy::Exclude);
        $headers = (new ReflectionProperty(RootCheck::class, 'headers'))->getValue($this->roots);
        self::assertInstanceOf(RequiredHeaders::class, $headers);
        $child = (new ReflectionProperty(RequiredHeaders::class, 'support'))->getValue($headers);
        self::assertInstanceOf(RequiredHeaders::class, $child);
        // Simulate the descriptor changing during the read without a filesystem race.
        $record = new ReflectionMethod(RequiredHeaders::class, 'record');
        self::assertSame($classification, $record->invoke($child, $this->base, 'other/Base.php', [$classification, null]));
        self::assertStringContainsString('could not be verified', $this->roots->support->problem ?? '');
        self::assertNull($this->roots->classification('other/Base.php'));
        self::assertSame([$this->invoice => true], $this->requests->requestedSources());
        self::assertNotNull($this->finish($this->collect())->supportProblem);
    }

    #[Test]
    #[TestWith([0, 'Assignment header observations: entry limit'])]
    #[TestWith([1, 'could not be read or classified'])]
    #[TestWith([1, 'delivered inputs differ', 'other/Changed.php'])]
    public function itKeepsTheFirstCauseWhenOrdinaryClassificationReturnsNull(int $entries, string $reason, string $name = 'other/Base.php'): void
    {
        $filter = $this->createMockForIntersectionOfInterfaces([GeneratedFileFilterInterface::class, HeaderClassifierInterface::class]);
        $filter->expects(self::once())->method('isGenerated')->willReturn(null);
        $filter->expects(self::never())->method('classifyHeader');
        $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), ['required'], GeneratedFilePolicy::Exclude, $this->root);
        $roots->observeAssignments(headerEntries: $entries);
        $provider = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter));
        self::assertInstanceOf(ProjectFiles::class, $provider);
        $headers = $provider->generatedFilter;
        self::assertInstanceOf(RequiredHeaders::class, $headers);
        $passes = $roots->passes();
        self::assertNotNull($passes);
        $passes->walked(['other/Base.php']);
        $passes->candidate([$this->base, false, $this->base]);
        $passes->published(0, $this->base, ['other/Base.php', false, false]);
        $file = new SplFileInfo($this->base);
        $roots->candidates(['other/Base.php' => $file]);
        unlink($this->base);
        self::assertNull($headers->isGenerated(new SplFileInfo($this->root->value() . '/' . $name), 'other/Base.php'));
        $inputs = $roots->support;
        self::assertNotNull($inputs);
        self::assertStringContainsString($reason, $inputs->problem ?? '');
        self::assertSame([], $inputs->files);
        self::assertSame([], $passes->winners);
        $inputs->selected([], [], []);
        self::assertStringContainsString($reason, $inputs->finalProblem() ?? '');
    }

    #[Test]
    public function itRefusesTheUnionBeforeCopyingAnUnfundedRequiredIndex(): void
    {
        $this->start(GeneratedFilePolicy::Include, new InventoryBudget(storageBytes: 65536));
        $property = new ReflectionProperty(RootCheck::class, 'requested');
        $original = $property->getValue($this->roots);
        $required = [];
        for ($i = 0; $i < 1024; ++$i) {
            $required["/file-$i.php"] = true;
        }
        $property->setValue($this->roots, $required);
        self::assertSame($required, $this->requests->requestedSources());
        $property->setValue($this->roots, $original);
        self::assertStringContainsString('Assignment request index: memory reservation limit', $this->finish($this->collect())->supportProblem ?? '');
    }

    #[Test]
    public function itReusesTheRequiredTableAndRetainsOnlyOneFundedUnion(): void
    {
        $required = [];
        for ($i = 0; $i < 8192; ++$i) {
            $required["/file-$i.php"] = true;
        }
        foreach ([['required'], ['other', 'required']] as $paths) {
            $this->start(GeneratedFilePolicy::Include, paths: $paths, requestEntries: 2);
            $property = new ReflectionProperty(RootCheck::class, 'requested');
            $original = $property->getValue($this->roots);
            $property->setValue($this->roots, $required);
            $before = memory_get_usage();
            $first = $this->requests->requestedSources();
            $after = memory_get_usage();
            $retry = $this->requests->requestedSources();
            $again = memory_get_usage();
            self::assertSame($first, $retry);
            self::assertCount(\count($required) + \count($paths) - 1, $first);
            self::assertLessThan(32768, $again - $after);
            if (\count($paths) === 1) {
                self::assertLessThan(32768, $after - $before);
            }
            unset($first, $retry);
            $fallback = $this->requests->requestedSources();
            $released = memory_get_usage();
            self::assertSame($required, $fallback);
            self::assertLessThan(32768, $released - $before);
            $property->setValue($this->roots, $original);
            $this->finish($this->collect());
        }
    }

    #[Test]
    public function itChargesRepeatedSupportingHeadersWithoutChangingOrdinaryClassification(): void
    {
        $this->start(GeneratedFilePolicy::Exclude, headerEntries: 1);
        $headers = (new ReflectionProperty(RootCheck::class, 'headers'))->getValue($this->roots);
        self::assertInstanceOf(RequiredHeaders::class, $headers);
        self::assertFalse($headers->isGenerated(new SplFileInfo($this->base), 'other/Base.php'));
        self::assertNull($this->roots->classification('other/Base.php'));
        self::assertStringContainsString('Assignment header observations: entry limit', $this->finish($this->collect())->supportProblem ?? '');
    }

    #[Test]
    public function itDropsAllExtraRequestsAndTheirRecorderOnAMidRetryRefusal(): void
    {
        file_put_contents($this->root->value() . '/other/Second.php', '<?php');
        $this->start(GeneratedFilePolicy::Exclude, requestEntries: 3);
        $inputs = $this->roots->support;
        self::assertNotNull($inputs);
        self::assertCount(2, $inputs->delivered);
        $row = WeakReference::create($inputs->passes->winners['other/Base.php']);
        $headers = (new ReflectionProperty(RootCheck::class, 'headers'))->getValue($this->roots);
        self::assertInstanceOf(RequiredHeaders::class, $headers);
        $child = (new ReflectionProperty(RequiredHeaders::class, 'support'))->getValue($headers);
        self::assertInstanceOf(RequiredHeaders::class, $child);
        $recorder = WeakReference::create($child);
        unset($child);
        $first = $this->collect();
        self::assertCount(3, $first);
        $proof = WeakReference::create($first[$this->base]);
        $this->requests->accept(new stdClass(), $first);
        $this->previousBase = null;
        unset($first);
        $this->requests->reject('other/Second.php');
        self::assertNull($proof->get());
        self::assertNotNull($row->get());
        $retry = $this->collect();
        self::assertSame([$this->invoice], array_keys($retry));
        self::assertNull($row->get());
        self::assertNull($recorder->get());
        self::assertSame([], $inputs->passes->winners);
        self::assertSame([], $inputs->files);
        self::assertSame([], $inputs->delivered);
        self::assertSame([$this->invoice => true], $this->requests->requestedSources());
        self::assertStringContainsString('Assignment input requests: entry limit', $this->finish($retry)->supportProblem ?? '');
    }

    #[Test]
    public function itDropsTheHeaderPrefixAndKeepsTheFirstRefusal(): void
    {
        file_put_contents($this->root->value() . '/other/Second.php', '<?php');
        file_put_contents($this->root->value() . '/other/Third.php', '<?php');
        $this->start(GeneratedFilePolicy::Exclude, headerEntries: 1, requestEntries: 0);
        $inputs = $this->roots->support;
        self::assertNotNull($inputs);
        self::assertSame([], $inputs->files);
        self::assertSame([], $inputs->passes->winners);
        self::assertNull($this->roots->classification('other/Base.php'));
        self::assertNull($this->roots->classification('other/Third.php'));
        self::assertCount(4, $this->discovery->eligiblePaths);
        self::assertStringContainsString('Assignment header observations: entry limit', $this->finish($this->collect())->supportProblem ?? '');
    }

    #[Test]
    public function itVerifiesASelectedFileLinkAndRejectsLateReplacement(): void
    {
        symlink('other/Base.php', $this->root->value() . '/named.php');
        foreach ([false, true] as $replace) {
            $this->start(GeneratedFilePolicy::Exclude, paths: ['named.php', 'required']);
            $answers = $this->collect();
            self::assertArrayHasKey($this->root->value() . '/named.php', $answers);
            if ($replace) {
                rename($this->base, $this->base . '.old');
                copy($this->base . '.old', $this->base);
            }
            self::assertSame($replace, $this->finish($answers)->supportProblem !== null);
        }
    }

    #[Test]
    public function itRefusesARegularTargetReplacedBetweenTheTwoSelectionPasses(): void
    {
        $passes = new CandidatePasses(new AssignmentBudget($this->root, new InventoryBudget()));
        $passes->candidate([$this->base, false, $this->base]);
        rename($this->base, $this->base . '.saved');
        copy($this->base . '.saved', $this->base);
        $passes->published(0, $this->base, ['other/Base.php', false, false]);
        unlink($this->base);
        rename($this->base . '.saved', $this->base);
        self::assertNotNull($passes->problem);
        self::assertFalse($passes->confirmed());
    }

    #[Test]
    public function itRechecksGeneratedWinnersAndLateInspectionFailures(): void
    {
        $generated = $this->root->value() . '/other/Client.php';
        foreach (['stable', 'changed', 'inspection'] as $case) {
            file_put_contents($generated, "<?php\n// @generated");
            $this->start(GeneratedFilePolicy::Exclude);
            $answers = $this->collect();
            self::assertArrayNotHasKey($generated, $answers);
            if ($case === 'changed') {
                file_put_contents($generated, "<?php\n// @GENERATED");
            }
            $failures = $case === 'inspection'
                ? [new AnalysisFailure(RelativePath::fromString('other/Base.php'), AnalysisFailureKind::UnreadableFile, 'late')]
                : [];
            $coverage = $this->discovery->coverage($this->discovery->eligiblePaths, [], $failures);
            self::assertSame($case !== 'stable', $this->finish($answers, $coverage)->supportProblem !== null);
        }
    }

    #[Test]
    public function itRejectsAChangedDiscardedAliasWithoutReadingItsContents(): void
    {
        $alias = $this->root->value() . '/alias.php';
        symlink('other/Base.php', $alias);
        foreach ([false, true] as $redirect) {
            $this->start(GeneratedFilePolicy::Exclude, paths: ['alias.php', 'other', 'required']);
            $answers = $this->collect();
            self::assertArrayNotHasKey($alias, $answers);
            if ($redirect) {
                unlink($alias);
                symlink('required/Invoice.php', $alias);
            }
            self::assertSame($redirect, $this->finish($answers)->supportProblem !== null);
        }
    }

    #[Test]
    public function itKeepsRequiredProofWhenSupportingAdmissionOrRereadsRunOut(): void
    {
        foreach ([
            'entry limit' => new InventoryBudget(entries: 1),
            'path byte limit' => new InventoryBudget(bytes: 1),
            'cumulative reread byte limit' => new InventoryBudget(rereadBytes: 1),
            'memory reservation limit' => new InventoryBudget(storageBytes: 1),
        ] as $reason => $budget) {
            $this->start(GeneratedFilePolicy::Include, $budget);
            self::assertStringContainsString($reason, $this->finish($this->collect())->supportProblem ?? '');
        }
    }

    #[Test]
    public function itNamesTheAssignmentHeaderBudgetWithoutChargingTheRequiredHeader(): void
    {
        $this->start(GeneratedFilePolicy::Exclude, headerEntries: 0);
        $evidence = $this->finish($this->collect());
        self::assertStringContainsString('Assignment header observations: entry limit', $evidence->supportProblem ?? '');
    }
}
