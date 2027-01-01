<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Run\Collection\CollectionObservation;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\AssignmentInputs;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidatePasses;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Observation\RootCheck;
use Qualimetrix\Analysis\Run\Preparation\AssignmentVerification;
use Qualimetrix\Analysis\Run\Preparation\CollectionRequests;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(AssignmentInputs::class)]
#[CoversClass(CandidatePasses::class)]
#[CoversClass(AssignmentVerification::class)]
final class AssignmentInputsTest extends TestCase
{
    private AbsolutePath $root;
    private string $base;
    private string $invoice;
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
    private function start(GeneratedFilePolicy $policy, ?InventoryBudget $budget = null, array $paths = ['other', 'required']): void
    {
        $architecture = $this->createMock(LayerPolicyPreparationInterface::class);
        $architecture->expects(self::once())->method('finishRequiredRoots')->willReturnCallback(function (object $binding, RequiredRootEvidence $evidence): void {
            self::assertSame($this->binding, $binding);
            $this->evidence = $evidence;
        });
        $roots = new RootCheck($architecture, ['required'], $policy, $this->root);
        $roots->observeAssignments($budget ?? new InventoryBudget());
        $this->requests = new CollectionRequests($roots);
        $provider = $this->requests->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()));
        $inputs = array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->root->value() . '/' . $path), $paths);
        $universe = new ProjectScopeUniverse($this->root, true, [], [], [], true, [], (new ComposerManifestReader())->read($this->root));
        $scope = new ProjectScopeMeasurement($universe, $inputs, ProjectScopeState::Covered, []);
        $run = new RunConfiguration([], $this->root, $policy, $scope, [], AutoloadDevPolicy::Exclude);
        $files = $provider->discover($run)->withoutReplay();
        $published = [];
        foreach ($files->eligibleFiles as $file) {
            $published[$file->getPathname()] = SourceReader::publishedPath($file, $this->root);
        }
        $this->discovery = DiscoveryResult::fromDiscovery($run, $scope, $files, array_values($published), $published);
        $this->requests->selected($this->discovery);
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
            self::assertSame($missing, $this->finish($answers)->supportProblem !== null);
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
        // Walk name, two passes, sealing and delivery recheck per file, one extra sample and one request.
        $this->start(GeneratedFilePolicy::Include, new InventoryBudget(entries: 12));
        $first = $this->collect();
        self::assertArrayHasKey($this->base, $first);
        $this->requests->accept(new stdClass(), $first);
        $this->requests->reject('rejected.php');
        $retry = $this->collect();
        self::assertArrayNotHasKey($this->base, $retry);
        self::assertStringContainsString('Assignment input requests: entry limit', $this->finish($retry)->supportProblem ?? '');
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
        $passes = new CandidatePasses($this->root, new InventoryBudget());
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
        // Two walk names, two selection passes, two sealed rows and one outside sample.
        $this->start(GeneratedFilePolicy::Exclude, new InventoryBudget(entries: 9));
        $evidence = $this->finish($this->collect());
        self::assertStringContainsString('Assignment header observations: entry limit', $evidence->supportProblem ?? '');
    }
}
