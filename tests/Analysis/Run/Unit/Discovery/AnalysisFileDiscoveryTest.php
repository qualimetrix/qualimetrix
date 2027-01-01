<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Discovery;

use ArrayObject;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\AuthoredExclude;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootSurvey;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Observation\RootCheck;
use Qualimetrix\Analysis\Run\Preparation\RootReconciliation;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

#[CoversClass(ProjectFiles::class)]
final class AnalysisFileDiscoveryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-discovery-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function itKeepsCustomFilterResultsWithoutClaimingProofForItsRead(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $alias = $root->value() . '/alias';
        symlink('src', $alias);
        $source = $root->value() . '/src/A.php';
        foreach ([null, true, false] as $answer) {
            file_put_contents($source, $answer === false ? "<?php\n// @generated" : '<?php');
            $filter = $this->createMock(GeneratedFileFilterInterface::class);
            $filter->expects(self::once())->method('isGenerated')->willReturn($answer);
            $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), ['src'], GeneratedFilePolicy::Exclude, $root);
            $provider = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter));
            $result = $provider->discover($this->configuration([$alias], GeneratedFilePolicy::Exclude));
            self::assertCount($answer === false ? 1 : 0, $result->eligibleFiles);
            self::assertCount($answer === true ? 1 : 0, $result->generatedExcludedFiles);
            self::assertCount($answer === null ? 1 : 0, $result->skippedEntries);
            self::assertNull($roots->classification('src/A.php'));
        }
    }

    #[Test]
    public function itOnlyWithdrawsCustomHeaderEvidenceForAnIdentifiedExtraWinner(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $name = 'src/A.php';
        $input = $root->value() . '/' . $name;
        file_put_contents($input, '<?php');
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::exactly(3))->method('isGenerated')->willReturn(false);
        $headers = new RequiredHeaders([], $root, $filter);
        $problems = new ArrayObject();
        $headers->support(RootSurvey::capture($root, ['src'])->files, [], static fn(): bool => true, $problems->append(...));
        self::assertFalse($headers->isGenerated(new SplFileInfo($name)));
        self::assertFalse($headers->isGenerated(new SplFileInfo($input . '.other')));
        self::assertCount(0, $problems);
        self::assertFalse($headers->isGenerated(new SplFileInfo($input)));
        self::assertSame(['A generated header supporting assignment could not be verified.'], $problems->getArrayCopy());
    }

    #[Test]
    #[TestWith([false, null, 'could not be verified'])]
    #[TestWith([true, null, 'could not be verified'])]
    #[TestWith([null, false, 'could not be read or classified'])]
    public function itReleasesExtraWinnersBeforeTheNextCustomClassification(?bool $first, ?bool $second, string $reason): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $src = $root->value() . '/src';
        foreach (['A.php', 'B.php'] as $name) {
            file_put_contents("$src/$name", '<?php');
        }
        $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), ['missing'], GeneratedFilePolicy::Exclude, $root);
        $roots->observeAssignments(headerEntries: 1);
        $inputs = $roots->support;
        self::assertNotNull($inputs);
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::exactly(2))->method('isGenerated')->willReturnCallback(static function () use ($inputs, $first, $second, $reason): ?bool {
            static $calls = 0;
            if (++$calls === 1) {
                self::assertCount(2, $inputs->files);

                return $first;
            }
            self::assertStringContainsString($reason, $inputs->problem ?? '');
            self::assertSame([], $inputs->files);
            self::assertSame([], $inputs->passes->winners);

            return $second;
        });
        $provider = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter));
        $files = $provider->discover($this->configuration([$src], GeneratedFilePolicy::Exclude));
        self::assertCount(1, $files->skippedEntries);
        self::assertCount($first === true ? 1 : 0, $files->generatedExcludedFiles);
        self::assertCount($first === true ? 0 : 1, $files->eligibleFiles);
        self::assertStringContainsString($reason, $inputs->problem ?? '');
    }

    #[Test]
    public function itUsesTheActualFirstMissingHeaderResultWithoutRereading(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $src = $root->value() . '/src';
        foreach (['A.php', 'B.php'] as $name) {
            file_put_contents("$src/$name", '<?php');
        }
        foreach (['early', 'both', 'other', 'false', 'changed', 'include', 'prior'] as $case) {
            $policy = $case === 'include' ? GeneratedFilePolicy::Include : GeneratedFilePolicy::Exclude;
            $filter = $this->createMock(GeneratedFileFilterInterface::class);
            $filter->expects(self::exactly($policy === GeneratedFilePolicy::Include ? 0 : 2))->method('isGenerated')
                ->willReturnCallback(static fn(SplFileInfo $file): ?bool => match ($case) {
                    'early', 'prior' => $file->getFilename() === 'A.php' ? null : false,
                    'both' => null,
                    'other' => $file->getFilename() === 'B.php' ? null : false,
                    default => false,
                });
            // Additional winners lose proof at classification; required winners still reach delivery.
            $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), ['src'], $policy, $root);
            $roots->observeAssignments(new InventoryBudget(entries: $case === 'prior' ? 1 : 2));
            $provider = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter));
            $files = $provider->discover($this->configuration([$src], $policy))->eligibleFiles;
            $paths = array_map(static fn(SplFileInfo $file): RelativePath => RelativePath::fromString('src/' . $file->getFilename()), $files);
            if ($case === 'changed') {
                $files[0] = new SplFileInfo($src . '/renamed.php');
            } elseif (!\in_array($case, ['early', 'both', 'prior'], true)) {
                array_shift($files);
                array_shift($paths);
            }
            $inputs = $roots->support;
            self::assertNotNull($inputs);
            if ($case === 'both') {
                self::assertNull($inputs->problem);
                self::assertCount(2, $inputs->passes->winners);
                self::assertSame([], $files);
            }
            if ($case === 'changed') {
                // A null callback for the same published name can refer to a different input.
                $inputs->passes->unreadable('src/A.php', $files[0]->getPathname());
            }
            $inputs->selected($files, $paths, []);
            self::assertStringContainsString(match ($case) {
                'early', 'both' => 'header',
                'prior' => 'Assignment candidate walk: entry limit',
                default => 'delivered inputs differ',
            }, $inputs->finalProblem() ?? '', $case);
            self::assertSame([], $inputs->files);
            self::assertSame([], $inputs->passes->winners);
        }
    }

    #[Test]
    public function itClassifiesReadableReplacementsWithoutProvingTheirHeaders(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $src = $root->value() . '/src';
        foreach (['A.php', 'B.php'] as $name) {
            file_put_contents("$src/$name", '<?php');
        }
        $headers = new RequiredHeaders(RootSurvey::capture($root, ['src'])->files, $root, new GeneratedFileFilter());
        foreach (['A.php' => '<?php', 'B.php' => "<?php\n// @generated"] as $name => $bytes) {
            rename("$src/$name", "$src/$name.saved");
            file_put_contents("$src/$name", $bytes);
        }
        $result = $this->discover([$src], GeneratedFilePolicy::Exclude, $headers);
        self::assertSame([], $result->skippedEntries);
        self::assertSame(['A.php'], $this->names($result));
        self::assertSame('src/B.php', $result->generatedExcludedFiles[0]->value());
        foreach (['A.php', 'B.php'] as $name) {
            self::assertNull($headers->verifiedClassification("src/$name"));
            rename("$src/$name.saved", "$src/$name");
            self::assertFalse($headers->isGenerated(new SplFileInfo("$src/$name")));
            self::assertNull($headers->verifiedClassification("src/$name"));
        }
    }

    #[Test]
    public function itBindsThePublishedHeaderToTheOriginalDirectoryAlias(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $alias = $root->value() . '/alias';
        symlink('src', $alias);
        mkdir($root->value() . '/other');
        foreach (['src', 'other'] as $directory) {
            file_put_contents($root->value() . "/$directory/F.php", "<?php\n// @generated");
        }
        $headers = new RequiredHeaders(RootSurvey::capture($root, ['src'])->files, $root, new GeneratedFileFilter());
        $result = $this->discover([$alias], GeneratedFilePolicy::Exclude, $headers);
        self::assertSame('src/F.php', $result->generatedExcludedFiles[0]->value());
        self::assertTrue($headers->verifiedClassification('src/F.php'));
        self::assertNull($headers->verifiedClassification('alias/F.php'));
        unlink($alias);
        symlink('other', $alias);
        self::assertNull($headers->verifiedClassification('src/F.php'));
        unlink($alias);
        symlink('src', $alias);
        self::assertNull($headers->verifiedClassification('src/F.php'));
    }

    #[Test]
    public function itCannotOmitAWinnerWhenTheNamedDirectoryChangesBeforeDelivery(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $alias = $root->value() . '/alias';
        mkdir($root->value() . '/other');
        foreach (['src', 'other'] as $directory) {
            file_put_contents($root->value() . "/$directory/A.php", '<?php');
        }
        mkdir($root->value() . '/unselected');
        file_put_contents($root->value() . '/unselected/Omitted.php', '<?php');
        foreach (GeneratedFilePolicy::cases() as $policy) {
            symlink('src', $alias);
            $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), ['src', 'unselected'], $policy, $root);
            $provider = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()));
            $run = $this->configuration([$alias], $policy);
            $result = $provider->discover($run)->withoutReplay();
            self::assertCount(1, $result->eligibleFiles);
            $input = $result->eligibleFiles[0]->getPathname();
            self::assertSame($alias . '/A.php', $input);
            unlink($alias);
            symlink('other', $alias);
            clearstatcache(true);
            $published = PathFactory::published(AbsolutePath::fromString($input), $root);
            self::assertSame('other/A.php', $published->value());
            $roots->selected($result->eligibleFiles, [$published]);
            self::assertSame([], $roots->requestedSources());
            $check = new RootReconciliation($roots, $roots->resurvey());
            $check->reconcile(new AnalysisCoverage([$published], [], []), []);
            self::assertSame(['unselected/Omitted.php' => 'omitted'], $check->files);
            self::assertSame(['src/A.php'], array_keys($check->routes->gaps));
            unlink($alias);
        }
    }

    #[Test]
    public function itRequestsTheStableAliasWithoutClassifyingAnAuthoredExclusion(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $alias = $root->value() . '/alias';
        symlink('src', $alias);
        file_put_contents($root->value() . '/src/A.php', '<?php');
        file_put_contents($root->value() . '/src/Hidden.php', "<?php\n// @generated");
        $exclude = new AuthoredExclude(
            new PathPattern(new SelectorDefinition(SelectorKind::Exact, 'src/Hidden.php')),
            [ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml')],
        );
        foreach (GeneratedFilePolicy::cases() as $policy) {
            $roots = new RootCheck(self::createStub(LayerPolicyPreparationInterface::class), ['src'], $policy, $root);
            $provider = $roots->discovery(new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter()));
            $result = $provider->discover($this->configuration([$alias], $policy, $exclude))->withoutReplay();
            self::assertSame(['A.php'], $this->names($result));
            self::assertSame(['src/A.php' => $alias . '/A.php'], $roots->winners);
            $published = PathFactory::published(AbsolutePath::fromString($alias . '/A.php'), $root);
            $roots->selected($result->eligibleFiles, [$published]);
            self::assertSame([$alias . '/A.php' => true], $roots->requestedSources());
            self::assertNull($roots->classification('src/Hidden.php'));
            self::assertTrue($roots->omitted('src/Hidden.php'));
            self::assertSame($policy === GeneratedFilePolicy::Exclude ? false : null, $roots->classification('src/A.php'));
        }
    }

    #[Test]
    public function itCannotRestoreProofAfterAMissingClassificationInput(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $path = $root->value() . '/src/A.php';
        file_put_contents($path, "<?php\n// @generated");
        $headers = new RequiredHeaders(RootSurvey::capture($root, ['src'])->files, $root, new GeneratedFileFilter());
        rename($path, $path . '.saved');
        self::assertNull($headers->isGenerated(new SplFileInfo($path)));
        rename($path . '.saved', $path);
        self::assertTrue($headers->isGenerated(new SplFileInfo($path)));
        self::assertNull($headers->verifiedClassification('src/A.php'));
    }

    #[Test]
    public function itNeverCertifiesRepeatedClassificationEvenWithIdenticalBytes(): void
    {
        $root = AbsolutePath::fromString($this->root)->canonicalize();
        $path = $root->value() . '/src/A.php';
        file_put_contents($path, '<?php');
        $headers = new RequiredHeaders(RootSurvey::capture($root, ['src'])->files, $root, new GeneratedFileFilter());
        self::assertFalse($headers->isGenerated(new SplFileInfo($path)));
        self::assertFalse($headers->verifiedClassification('src/A.php'));
        self::assertFalse($headers->isGenerated(new SplFileInfo($path)));
        self::assertNull($headers->verifiedClassification('src/A.php'));
    }

    #[Test]
    public function itUsesCapturedRunPathsForSelection(): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php');
        file_put_contents($this->root . '/Other.php', '<?php');
        $result = $this->discover([$this->root . '/src'], GeneratedFilePolicy::Include);

        self::assertSame(['A.php'], $this->names($result));
        self::assertSame(1, $result->candidates->count);
    }

    #[Test]
    public function itDeduplicatesOverlappingRootsByProjectRelativePath(): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php');
        $result = $this->discover([$this->root, $this->root . '/src'], GeneratedFilePolicy::Include);

        self::assertSame(['A.php'], $this->names($result));
        self::assertSame(1, $result->candidates->count);
    }

    #[Test]
    public function itPrefersTheSelectedRegularTargetToNamedLinksAndKeepsAHardlink(): void
    {
        $target = $this->root . '/src/Target.php';
        file_put_contents($target, '<?php');
        symlink($target, $this->root . '/src/First.php');
        symlink($target, $this->root . '/src/Second.php');
        link($target, $this->root . '/src/Hard.php');

        $result = $this->discover([$this->root . '/src'], GeneratedFilePolicy::Include);
        self::assertSame(['Hard.php', 'Target.php'], $this->names($result));
        self::assertSame(2, $result->candidates->count);
    }

    #[Test]
    public function itKeepsGeneratedFilesAsExplicitExcludedTerminalStates(): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php');
        file_put_contents($this->root . '/src/Generated.php', "<?php\n// @generated\n");
        $result = $this->discover([$this->root . '/src'], GeneratedFilePolicy::Exclude);

        self::assertSame(['A.php'], $this->names($result));
        self::assertSame(['src/Generated.php'], array_map(static fn($path): string => $path->value(), $result->generatedExcludedFiles));
        self::assertSame(2, $result->candidates->count);
        $compact = $result->withoutReplay();
        self::assertNotNull($result->candidates->sources);
        self::assertNull($compact->candidates->sources);
        self::assertSame(2, $compact->candidates->count);
        self::assertSame($result->eligibleFiles, $compact->eligibleFiles);
        self::assertSame($result->generatedExcludedFiles, $compact->generatedExcludedFiles);
        self::assertSame($compact, $compact->withoutReplay());
    }

    #[Test]
    public function itKeepsTheCandidateWhenTheGeneratedHeaderCannotBeRead(): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php');
        $filter = self::createStub(GeneratedFileFilterInterface::class);
        $filter->method('isGenerated')->willReturn(null);
        $result = $this->discover([$this->root . '/src'], GeneratedFilePolicy::Exclude, $filter);

        self::assertSame(1, $result->candidates->count);
        self::assertNotNull($result->candidates->sources);
        self::assertSame(['src/A.php'], array_keys($result->candidates->sources->files));
        self::assertSame([], $result->eligibleFiles);
        self::assertSame([], $result->generatedExcludedFiles);
        self::assertCount(1, $result->skippedEntries);
    }

    #[Test]
    public function itIncludesGeneratedFilesWithoutAllocatingExcludedStates(): void
    {
        file_put_contents($this->root . '/src/Generated.php', "<?php\n// @generated\n");
        $filter = $this->createMock(GeneratedFileFilterInterface::class);
        $filter->expects(self::never())->method('isGenerated');
        $result = $this->discover([$this->root . '/src'], GeneratedFilePolicy::Include, $filter);

        self::assertSame(['Generated.php'], $this->names($result));
        self::assertSame([], $result->generatedExcludedFiles);
    }

    #[Test]
    public function itSelectsEligibleFilesWithoutReadingFindingOptions(): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php');
        $result = $this->discover([$this->root . '/src'], GeneratedFilePolicy::Exclude);

        self::assertSame(['A.php'], $this->names($result));
        self::assertSame(1, $result->candidates->count);
        self::assertSame([], $result->selectorVerdicts);
    }

    /** @param list<string> $paths */
    private function discover(array $paths, GeneratedFilePolicy $policy, ?GeneratedFileFilterInterface $filter = null): DiscoveredProjectFiles
    {
        return (new ProjectFiles(new ProjectWalk(new EntryInspector()), $filter ?? new GeneratedFileFilter()))->discover($this->configuration($paths, $policy));
    }

    /** @param list<string> $paths */
    private function configuration(array $paths, GeneratedFilePolicy $policy, ?AuthoredExclude $exclude = null): RunConfiguration
    {
        $root = AbsolutePath::fromString($this->root);
        $absolutePaths = array_map(AbsolutePath::fromString(...), $paths);
        $universe = new ProjectScopeUniverse($root, true, [], [], [], true, [], (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read($root));
        return new RunConfiguration(
            pathExcludes: $exclude === null ? [] : [$exclude->pattern],
            projectRoot: $root,
            generatedFilePolicy: $policy,
            projectScope: new ProjectScopeMeasurement($universe, $absolutePaths, ProjectScopeState::Covered, []),
            authoredPathExcludes: $exclude === null ? [] : [$exclude],
            autoloadDevPolicy: AutoloadDevPolicy::Exclude,
        );
    }

    /** @return list<string> */
    private function names(DiscoveredProjectFiles $result): array
    {
        return array_map(static fn(SplFileInfo $file): string => $file->getFilename(), $result->eligibleFiles);
    }
}
