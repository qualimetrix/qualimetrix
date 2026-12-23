<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Observation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterCandidate;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterCandidates;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterScope;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterSelection;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterSelector;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterStream;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use UnexpectedValueException;

#[CoversClass(RosterRecords::class)]
#[CoversClass(RosterCandidate::class)]
#[CoversClass(RosterCandidates::class)]
#[CoversClass(RosterScope::class)]
#[CoversClass(RosterSelection::class)]
#[CoversClass(RosterSelector::class)]
#[CoversClass(RosterStream::class)]
final class RosterRecordsTest extends TestCase
{
    #[Test]
    public function itSeparatesPublishedCoverageFromPrivateWalkFacts(): void
    {
        $roster = self::roster();
        $rows = iterator_to_array(RosterRecords::encode($roster));
        foreach ($rows as $row) {
            self::assertIsList($row);
            self::assertIsString($row[0]);
            self::assertNotContains($roster->evidence['outcomes'][0]->slot->correlation, $row);
        }
        $view = RosterRecords::decode($rows, $roster->evidence['outcomes'], 1000, 100000);
        self::assertTrue($view['reusable']);
        self::assertSame($roster->selection['roots'], $view['roots']);
        self::assertSame(['A.php'], $view['analyzedFiles']);
        self::assertSame(['G.php'], $view['generatedExcludedFiles']);
        self::assertSame(['001'], $view['excluded']);
        self::assertSame([['directory-symlink', '123']], $view['failures']);
        self::assertSame($roster->declarationLines, $view['declarationLines']);
        self::assertSame($roster->selection['candidates'], $view['selection']['candidates']);
        self::assertSame('0', $view['selection']['winnerLinks']);
        self::assertSame(['a\b', 'a', ''], $view['selection']['removedCode']);
        self::assertSame(['generated'], $view['scope']['withheldBy']);
        self::assertSame('unmatched', $view['selection']['selectorVerdicts'][0]['outcome']);
        self::assertSame('installed-writer', $view['scope']['excludeSelectors'][0]['outcome']);
        self::assertSame([['file', "/private/\xff", null], ['cli', '--config', null]], $view['selection']['selectorVerdicts'][0]['sources'][0]);
    }

    #[Test]
    #[TestWith(['retry', 'parse'])]
    #[TestWith(['inspection', 'unreadable-file'])]
    #[TestWith(['missing-proof', null])]
    public function itPreservesRawWinnersWithoutCertifyingReuse(string $variant, ?string $failure): void
    {
        $base = self::roster();
        $selection = $base->selection;
        $selection['problem'] = 'incomplete-collection';
        $selection['winnerLinks'] = '';
        $selection['candidates'][0] = self::candidate('A.php', 'eligible');
        $evidence = $base->evidence;
        $coverage = $base->coverage;
        if ($failure === null) {
            $record = SourceRecord::encode($evidence['outcomes'][0]);
            $record[6] = null;
            $evidence['outcomes'][0] = SourceRecord::decode($record);
        } else {
            $evidence[$variant === 'retry' ? 'removedPaths' : 'inspectionFailures'][] = 'A.php';
            $coverage['analyzedFiles'] = [];
            $coverage['failures'][] = ['A.php', $failure];
        }
        $roster = new SourceRoster($variant === 'retry' ? [] : $base->declarationLines, $evidence, $coverage, $selection, $base->scope);
        $view = RosterRecords::decode(RosterRecords::encode($roster), $evidence['outcomes'], 1000, 100000);
        self::assertFalse($view['reusable']);
        self::assertSame($evidence['removedPaths'], $view['removedPaths']);
        self::assertSame($evidence['inspectionFailures'], $view['inspectionFailures']);
        self::assertSame($selection['candidates'], $view['selection']['candidates']);
    }

    #[Test]
    #[TestWith(['roster', 3, false])]
    #[TestWith(['selection', 5, 0])]
    #[TestWith(['root', 1, 'private'])]
    #[TestWith(['address', 2, '/alias/..'])]
    #[TestWith(['link', 2, 0])]
    #[TestWith(['winner', 1, 1])]
    #[TestWith(['winner', 2, '2'])]
    #[TestWith(['sample', 1, '/private/another'])]
    #[TestWith(['candidate', 8, 'earlier-link'])]
    #[TestWith(['skip', 1, '/private'])]
    #[TestWith(['skipped', 2, 'parse'])]
    #[TestWith(['namespace', 1, 'Other'])]
    #[TestWith(['selector', 2, 'removed'])]
    #[TestWith(['origin', 1, 'unknown'])]
    #[TestWith(['withheld', 1, 'unknown'])]
    #[TestWith(['analyzedFiles', 1, 'G.php'])]
    #[TestWith(['failure', 1, 'processing'])]
    #[TestWith(['failure', 2, 123])]
    #[TestWith(['site', 1, 'declaration:class:A@G.php'])]
    #[TestWith(['site', 2, 0])]
    #[TestWith(['end-roster', 1, -1])]
    public function itRefusesInconsistentFacts(string $tag, int $index, mixed $value): void
    {
        $roster = self::roster();
        $rows = iterator_to_array(RosterRecords::encode($roster));
        $position = array_search($tag, array_column($rows, 0), true);
        self::assertIsInt($position);
        $rows[$position][$index] = $value;
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid roster records.');
        RosterRecords::decode($rows, $roster->evidence['outcomes'], 1000, 100000);
    }

    #[Test]
    public function itRequiresACompleteOrderedBoundedStream(): void
    {
        $roster = self::roster();
        $rows = iterator_to_array(RosterRecords::encode($roster));
        foreach ([
            [[], 1000, 100000],
            [\array_slice($rows, 0, -1), 1000, 100000],
            [[...$rows, null], 1000, 100000],
            [[$rows[0], $rows[2], $rows[1], ...\array_slice($rows, 3)], 1000, 100000],
            [[$rows[0], ['selection']], 1000, 100000],
            [$rows, 1, 100000],
            [$rows, 1000, 1],
        ] as [$records, $entries, $bytes]) {
            try {
                RosterRecords::decode($records, $roster->evidence['outcomes'], $entries, $bytes);
                self::fail('Invalid roster accepted.');
            } catch (UnexpectedValueException $error) {
                self::assertNull($error->getPrevious());
            }
        }
    }

    private static function roster(): SourceRoster
    {
        $source = SourceRecord::decode([
            str_repeat("\0", 16), 0, '/private/A.php', 'A.php',
            ['/private/A.php', 1, 2, 0, 3, 4], null, [hash('sha256', ''), 0, false],
        ]);
        $origin = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, "/private/\xff")
            ->importedThrough(ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--config'));
        $selector = ExcludeSelectorVerdict::fromMeasuredFacts(
            new PathPattern(SelectorDefinition::fromKindAndValue('exact', 'unused')),
            [$origin],
            [],
            [],
            null,
            null,
            [],
            true,
        );
        $removed = RemovedCodeNamespaces::known(['A\B', '']);

        return new SourceRoster(
            ['declaration:class:A@A.php' => 3],
            ['outcomes' => [$source], 'removedPaths' => [], 'inspectionFailures' => []],
            [
                'analyzedFiles' => [RelativePath::fromString('A.php')],
                'generatedExcludedFiles' => [RelativePath::fromString('G.php')],
                'excluded' => [RelativePath::fromString('001')],
                'failures' => [['123', 'directory-symlink']],
            ],
            [
                'policy' => 'Exclude', 'problem' => null, 'winnerLinks' => '0',
                'candidates' => [0, self::candidate('G.php', 'generated')],
                'roots' => [['/private', 'Directory']], 'addresses' => ['/private' => '/private'], 'links' => ['/private' => false],
                'skips' => [['123', 'DirectoryLink', true, '/elsewhere']], 'skippedEntries' => [['/private/123', 'directory-symlink']],
                'namedExcluded' => [RelativePath::fromString('001')], 'selectorVerdicts' => [$selector],
                'missingByPaths' => [], 'unlistableOutside' => [], 'hiddenOutsideDirectories' => [],
                'namedFilesOnly' => false, 'generatedExcluded' => 1, 'unlistableOutsideRoot' => null, 'removedCode' => $removed,
            ],
            new ProjectScopeJudgement([ProjectScopeDoor::Generated], [], [$selector->withInstalledWriter()], $removed, [$origin->describe()]),
        );
    }

    /**
     * @phpstan-return array{input:string,walkName:string,published:string,linkFlags:array{bool,bool},regularTarget:string,linkTarget:false,decision:string,binding:array{canonicalPath:string,device:int,inode:int,size:int,mtime:int,ctime:int}}
     */
    private static function candidate(string $name, string $decision): array
    {
        $path = '/private/' . $name;

        return [
            'input' => $path, 'walkName' => $name, 'published' => $name, 'linkFlags' => [false, false],
            'regularTarget' => $path, 'linkTarget' => false, 'decision' => $decision,
            'binding' => ['canonicalPath' => $path, 'device' => 1, 'inode' => 2, 'size' => 0, 'mtime' => 3, 'ctime' => 4],
        ];
    }
}
