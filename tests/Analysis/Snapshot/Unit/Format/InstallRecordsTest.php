<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallAnswerRecord;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallConsistency;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallMetadataRecord;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecordStream;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Core\Symbol\ClassType;
use UnexpectedValueException;

#[CoversClass(InstallRecords::class)]
#[CoversClass(InstallAnswerRecord::class)]
#[CoversClass(InstallConsistency::class)]
#[CoversClass(InstallMetadataRecord::class)]
#[CoversClass(InstallRecordStream::class)]
final class InstallRecordsTest extends TestCase
{
    #[Test]
    public function itPreservesExactRequestsAndAllComposerFactShapes(): void
    {
        $install = self::fixture();
        $restored = InstallRecords::decode(self::lines($install), 500, 10_000);
        self::assertEquals($install, $restored);
        self::assertSame($install->metadata, $restored->metadata);
        self::assertSame(array_keys($install->answers), array_keys($restored->answers));
        self::assertSame($install->demands, $restored->demands);
        $closed = new ClosedInstall($restored);
        self::assertNull($closed->declaredSpelling('LIB\Base'));
        foreach ($install->demands as $question) {
            if (\is_bool($question)) {
                self::assertSame($question, $closed->isConfigured());
            } else {
                self::assertEquals($install->answers[$question]->answer, $closed->supertypesOf($question));
            }
        }
        self::assertTrue($closed->exhausted());
    }

    #[Test]
    #[TestWith(['placements', 2, null])]
    #[TestWith(['placements', 2, '/other'])]
    #[TestWith(['placements', 1, 'example'])]
    #[TestWith(['discovery', 2, '/other'])]
    #[TestWith(['discovery', 1, '/other'])]
    #[TestWith(['project', 1, '/other'])]
    public function itRefusesContradictoryReusableProof(string $tag, int $column, ?string $value): void
    {
        $rows = iterator_to_array(self::lines(self::reusable()));
        $index = array_search($tag, array_column($rows, 0), true);
        self::assertIsInt($index);
        $rows[$index][$column] = $value;
        $this->expectException(UnexpectedValueException::class);
        InstallRecords::decode($rows, 100, 1_000);
    }

    #[Test]
    #[TestWith(['discovery'])]
    #[TestWith(['project'])]
    #[TestWith(['roots'])]
    #[TestWith(['placements'])]
    #[TestWith(['omissions'])]
    public function itRequiresEvidenceForIncompleteInstallsToo(string $group): void
    {
        $install = self::fixture();
        $facts = $install->metadata;
        unset($facts[$group]);
        $incomplete = new InstallEvidence(true, $install->answers, $install->demands, $facts, false);
        $this->expectException(UnexpectedValueException::class);
        InstallRecords::decode(self::lines($incomplete), 500, 10_000);
    }

    #[Test]
    public function itKeepsPriorPlacementsAndDeduplicatesRootsInDiscoveryOrder(): void
    {
        $install = self::reusable();
        $facts = $install->metadata;
        $facts['project'] = [['/alias', ['/nested/lib', '/alias/src', '/nested/lib']]];
        $facts['discovery'] = [['/nested/lib', '/nested'], ['/alias/src', '/none'], ['/nested/lib', '/nested'], ['/alias', '/none']];
        $facts['roots'] = [['/nested', '/none']];
        $facts['placements'] = [['Example', null], ['Other', '/nested/other'], ['Example', '/none/example'], ['example', '/none/example']];
        $retry = new InstallEvidence(true, $install->answers, $install->demands, $facts, false);
        self::assertEquals($retry, InstallRecords::decode(self::lines($retry), 100, 1_000));
        $facts['roots'] = [['/none', '/nested']];
        $reversed = new InstallEvidence(true, $install->answers, $install->demands, $facts, false);
        $this->expectException(UnexpectedValueException::class);
        InstallRecords::decode(self::lines($reversed), 100, 1_000);
    }

    #[Test]
    #[TestWith(['missing'])]
    #[TestWith(['files'])]
    public function itAllowsConflictingFileProbesOnlyForHistoricalEvidence(string $group): void
    {
        $install = self::reusable();
        $facts = $install->metadata;
        $facts[$group][] = $group === 'missing' ? ['/none/composer.json'] : ['/none/composer.json', 4, hash('sha256', 'else')];
        $history = new InstallEvidence(true, $install->answers, $install->demands, $facts, false);
        self::assertEquals($history, InstallRecords::decode(self::lines($history), 100, 1_000));
        $forged = new InstallEvidence(true, $install->answers, $install->demands, $facts, true);
        $this->expectException(UnexpectedValueException::class);
        InstallRecords::decode(self::lines($forged), 100, 1_000);
    }

    #[Test]
    public function itChecksSourceConsistencyAcrossExactRequestsInAReusableInstall(): void
    {
        $install = self::reusable();
        $rows = iterator_to_array(self::lines($install));
        self::assertEquals($install, InstallRecords::decode($rows, 100, 1_000));
        $rows[2][4] = hash('sha256', 'else');
        $this->expectException(UnexpectedValueException::class);
        InstallRecords::decode($rows, 100, 1_000);
    }

    private static function reusable(): InstallEvidence
    {
        $digest = hash('sha256', 'test');
        $type = new ExternalSupertypes(true, 'Example', ClassType::Class_, null, [], [], false, false, null);
        $read = new InstallAnswer($type, '/none/example', 4, $digest);

        return new InstallEvidence(true, ['Example' => $read, 'example' => $read], [true, 'example'], [
            'discovery' => [['/none', '/none']], 'project' => [['/none', []]], 'roots' => [['/none']],
            'files' => [['/none/composer.json', 4, $digest]],
            'placements' => [['Example', '/none/example'], ['example', '/none/example']],
        ], true);
    }

    #[Test]
    public function itStreamsLargePathAndDeclarationListsAcrossBoundedLines(): void
    {
        $names = array_map(static fn(int $i): string => 'LongInterfaceName' . $i, range(1, 5_000));
        $answer = new ExternalSupertypes(true, 'Example', ClassType::Interface_, null, $names, [], false, false, null);
        $install = new InstallEvidence(true, [
            'Example' => new InstallAnswer($answer, '/none/example', 4, hash('sha256', 'test')),
        ], [], [
            'project' => [['/none', []]], 'roots' => [['/none']], 'discovery' => [['/none', '/none']],
            'globs' => [['/none/*', $names]],
            'placements' => [['Example', '/none/example']],
        ], false);
        self::assertEquals($install, InstallRecords::decode(self::lines($install), 11_000, 300_000));
    }

    #[Test]
    public function itKeepsEmptyRootsAndFalseConfigurationQuestions(): void
    {
        $install = new InstallEvidence(false, [], [false, false], [
            'project' => [['/none', []]], 'roots' => [[]], 'discovery' => [['/none', null]],
            'omissions' => [[
                'cause' => 'unresolvable', 'candidate' => '/none', 'startDirectory' => null,
                'lastDirectory' => null, 'visitedLevels' => 0,
            ]],
        ], false);
        self::assertEquals($install, InstallRecords::decode(self::lines($install), 20, 200));
    }

    #[Test]
    #[DataProvider('corruptions')]
    public function itRejectsDamagedEvidence(string $tag, int $column, mixed $replacement): void
    {
        $rows = iterator_to_array(InstallRecords::encode(self::fixture()));
        $index = array_search($tag, array_column($rows, 0), true);
        self::assertIsInt($index);
        $rows[$index][$column] = $replacement;
        $this->expectException(UnexpectedValueException::class);
        InstallRecords::decode($rows, 500, 10_000);
    }

    /** @return iterable<string, array{string, int, mixed}> */
    public static function corruptions(): iterable
    {
        yield 'non-boolean' => ['install', 1, 1];
        yield 'incomplete metadata cannot be reusable' => ['install', 2, true];
        yield 'overflow' => ['install', 3, \PHP_INT_MAX];
        yield 'extra groups' => ['install', 5, 0];
        yield 'unknown row' => ['demand', 0, 'unexpected'];
        yield 'unanswered spelling' => ['demand', 1, 'lib\BASE'];
        yield 'probe differs' => ['demand', 1, false];
        yield 'negative length' => ['answer', 3, -1];
        yield 'missing digest' => ['answer', 4, null];
        yield 'invalid digest' => ['answer', 4, str_repeat('g', 64)];
        yield 'unplaced declaration' => ['answer', 5, false];
        yield 'wrong identity' => ['answer', 6, 'Other'];
        yield 'unknown type' => ['answer', 7, 'object'];
        yield 'unreadable declaration' => ['answer', 11, 'failure'];
        yield 'wrong ancestry count' => ['answer', 12, 0];
        yield 'nested name' => ['trait', 1, ['T']];
        yield 'invalid metadata length' => ['files', 2, false];
        yield 'invalid metadata digest' => ['files', 3, 'bad'];
        yield 'unknown omission' => ['omissions', 1, 'unknown'];
        yield 'different omission candidate' => ['omissions', 2, '/none'];
        yield 'unaccounted discovery hit' => ['discovery', 2, '/extra'];
        yield 'unaccounted miss' => ['placements', 1, 'LIB\Base'];
        yield 'wrong group' => ['metadata', 1, 'future'];
        yield 'associative tuple' => ['project', 9, 0];
        yield 'invalid glob' => ['globs', 2, true];
    }

    #[Test]
    public function itRefusesRepetitionTruncationAndExhaustedAllowances(): void
    {
        $rows = iterator_to_array(InstallRecords::encode(self::fixture()));
        $duplicate = $rows;
        $duplicate[0][3]++;
        array_splice($duplicate, 1, 0, \array_slice($rows, 1, 4));
        foreach ([[$duplicate, 500, 10_000], [\array_slice($rows, 0, -1), 500, 10_000], [$rows, 10, 10_000], [$rows, 500, 5]] as [$input, $entries, $bytes]) {
            try {
                InstallRecords::decode($input, $entries, $bytes);
                self::fail('Expected installation refusal.');
            } catch (UnexpectedValueException $failure) {
                self::assertStringNotContainsString('/none', $failure->getMessage());
            }
        }
    }

    /** @return iterable<list<mixed>> */
    private static function lines(InstallEvidence $install): iterable
    {
        foreach (InstallRecords::encode($install) as $record) {
            yield RecordLine::decode(RecordLine::encode($record));
        }
    }

    private static function fixture(): InstallEvidence
    {
        $answer = new ExternalSupertypes(true, 'Lib\Base', ClassType::Class_, 'ParentType', ['I', 'J'], ['T'], true, true, null);
        $miss = new InstallAnswer(ExternalSupertypes::notPlaced(), null, null, null);
        $digest = hash('sha256', 'test');
        $path = "/none/\xff.php";

        return new InstallEvidence(true, [
            'lib\Base' => new InstallAnswer($answer, $path, 4, $digest),
            'LIB\Base' => $miss,
            '012' => $miss,
            'Broken' => new InstallAnswer(ExternalSupertypes::unreadable('parse'), '/none/broken', 0, hash('sha256', '')),
            'Lost' => new InstallAnswer(ExternalSupertypes::unreadable('read'), '/none/lost', null, null),
        ], [true, '012', 'lib\Base', true, 'Broken', 'Lost', 'lib\Base'], [
            'discovery' => [['/other', null], ['/none', '/none']],
            'project' => [['/none', ['/other']]],
            'roots' => [['/none']],
            'omissions' => [[
                'cause' => 'filesystem-root', 'candidate' => '/other', 'startDirectory' => '/other',
                'lastDirectory' => '/', 'visitedLevels' => 2,
            ]],
            'files' => [['/none/composer.json', 4, $digest], ['/other/composer.json', null, null]],
            'missing' => [['/none/composer.lock']],
            'vendors' => [['/none', '/none/vendor', null]],
            'manifests' => [['/none', 'read', 'vendor']],
            'psr4' => [['', '/none']],
            'classmap' => [['Lib\Base', $path]],
            'paths' => [[$path, $path], ['/other', null]],
            'placements' => [['lib\Base', $path], ['LIB\Base', null], ['012', null], ['Broken', '/none/broken'], ['Lost', '/none/lost']],
            'unreadable' => [['/other/composer.json']],
            'skipped' => [['/none/map', 50_000_000]],
            'globs' => [['/none/*', [$path]], ['/other/*', false], ['/empty/*', []]],
        ], false);
    }
}
