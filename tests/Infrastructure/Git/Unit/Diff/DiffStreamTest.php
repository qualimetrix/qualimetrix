<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Git\Unit\Diff;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Git\Diff\DiffStream;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

#[CoversClass(DiffStream::class)]
final class DiffStreamTest extends TestCase
{
    private const string OLD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string NEW = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string ZERO = '0000000000000000000000000000000000000000';
    private const string BOTH = ':100644 100644 ' . self::OLD . ' ' . self::NEW . ' ';
    private const string WORK = ':100644 100644 ' . self::OLD . ' ' . self::ZERO . " M\0x\0";
    private const string INDEX = 'index ' . self::OLD . '..' . self::NEW . " 100644\n";
    private const string LABELS = "--- a/x\n+++ b/x\n";
    private const string HEADER = "diff --git a/x b/x\n" . self::INDEX . self::LABELS;
    private const string REPLACE = "@@ -1 +1 @@\n-old\n+new\n";
    private const string RENAME = "R100\0p\0q\0\0diff --git a/p b/q\nsimilarity index 100%\nrename from p\nrename to q\n";
    private const string REORDER = "--- a/p\n+++ b/q\n@@ -1,2 +1,2 @@\n-first\n second\n+first\n";

    #[Test]
    public function itSeparatesEmptyFromIncompleteObservations(): void
    {
        self::assertSame([], (new DiffStream(false, false))->finish());
        self::assertSame([], self::patch(''));
        self::assertNull(self::patch("\0"));
        self::assertNull(self::patch(self::WORK));
        self::assertNull(self::patch(self::WORK . "\0"));
        self::assertNull(self::patch(self::WORK . "\0diff --git a/x b/x\n"));
    }

    #[Test]
    public function itPreservesRawSidesAndCopySourcesAcrossSingleByteChunks(): void
    {
        $stream = new DiffStream(false, false);
        $input = ':000000 100755 ' . self::ZERO . ' ' . self::NEW . " A\0a\0"
            . self::BOTH . "C075\0old\0b\0" . self::BOTH . "R099\0old\0new\0"
            . ':100644 000000 ' . self::OLD . ' ' . self::ZERO . " D\0gone\0" . self::WORK;
        foreach (str_split($input) as $byte) {
            $stream->push($byte);
        }

        $old = new DiffSide('old', '100644', self::OLD);
        self::assertEquals([
            new DiffRecord('A', null, null, new DiffSide('a', '100755', self::NEW)),
            new DiffRecord('C', 75, $old, new DiffSide('b', '100644', self::NEW)),
            new DiffRecord('R', 99, $old, new DiffSide('new', '100644', self::NEW)),
            new DiffRecord('D', null, new DiffSide('gone', '100644', self::OLD), null),
            new DiffRecord('M', null, new DiffSide('x', '100644', self::OLD), new DiffSide('x', '100644', null)),
        ], $stream->finish());
    }

    #[Test]
    #[DataProvider('badRaw')]
    public function itRefusesMalformedRawWithoutPublishingEarlierRows(string $bytes): void
    {
        $stream = new DiffStream(false, false);
        $stream->push(self::WORK);
        $stream->push($bytes);
        $stream->push(self::BOTH . "M\0tail\0");
        self::assertNull($stream->finish());
    }

    /** @return iterable<string, array{string}> */
    public static function badRaw(): iterable
    {
        foreach (['X', 'U', 'Q', 'A', 'D', 'T', 'M100', 'R', 'R9', 'C101'] as $status) {
            yield $status => [self::BOTH . $status . "\0a\0"];
        }

        yield 'duplicate' => [self::WORK];
        yield 'combined' => [':' . self::BOTH . "M\0a\0"];
        yield 'same name' => [self::BOTH . "R090\0a\0a\0"];
        yield 'unterminated' => [self::BOTH . "M\0a"];
        yield 'missing destination' => [self::BOTH . "R080\0a\0"];
        yield 'invalid mode' => [str_replace('100644', '100600', self::BOTH) . "M\0a\0"];
        yield 'zero source' => [str_replace(self::OLD, self::ZERO, self::BOTH) . "M\0a\0"];
        yield 'width' => [str_replace(self::NEW, str_repeat('b', 64), self::BOTH) . "M\0a\0"];
        yield 'abbreviation' => [str_replace(self::OLD, 'abc1234', self::BOTH) . "M\0a\0"];
        yield 'mixed formats' => [str_replace([self::OLD, self::NEW], [str_repeat('a', 64), str_repeat('b', 64)], self::BOTH) . "M\0a\0"];
        yield 'over limit' => [self::BOTH . "M\0" . str_repeat('a', 65537) . "\0"];
        yield 'traversal' => [self::BOTH . "M\0a/../b\0"];
        yield 'unexpected patch' => ["\0" . self::HEADER . self::REPLACE];
    }

    #[Test]
    public function itRejectsAnUnknownRawDestinationForFrozenEndpoints(): void
    {
        $bytes = self::WORK . "\0" . self::HEADER . self::REPLACE;
        $stream = new DiffStream(patch: true, collectLines: true, workingTree: false);
        $stream->push($bytes);
        self::assertNull($stream->finish());
        $working = new DiffStream(patch: true, collectLines: true, workingTree: true);
        $working->push($bytes);
        $records = $working->finish();
        self::assertNotNull($records);
        self::assertCount(1, $records);
        self::assertSame(self::NEW, $records[0]->right?->id);
    }

    #[Test]
    public function itRecoversBothWidthsAtEverySplitAndSkipsSourceBytes(): void
    {
        $body = "@@ -1,2 +1,5 @@ context\n-old\n+++ a/fake\n+@@ -2 +2 @@\n same\n+diff --git a/x b/x\n+last\n\\ No newline at end of file\n";
        foreach ([40, 64] as $width) {
            $id = str_repeat('b', $width);
            $bytes = str_replace(
                [self::OLD, self::NEW, self::ZERO],
                [str_repeat('a', $width), $id, str_repeat('0', $width)],
                self::WORK . "\0" . self::HEADER . $body,
            );
            for ($i = 0; $i <= \strlen($bytes); ++$i) {
                $stream = new DiffStream(true, true, true);
                $stream->push(substr($bytes, 0, $i));
                $stream->push(substr($bytes, $i));
                $result = $stream->finish();
                self::assertNotNull($result);
                self::assertSame($id, $result[0]->right?->id);
                self::assertSame([[1, 2], [4, 5]], $result[0]->addedLines);
            }
        }
    }

    #[Test]
    public function itDiscardsLongBodiesAndCoalescesAdjacentRanges(): void
    {
        $stream = new DiffStream(true, true, true);
        $stream->push(self::WORK . "\0" . self::HEADER . "@@ -0,0 +1 @@\n+");
        $chunk = str_repeat('a', 65536);
        for ($i = 0; $i < 128; ++$i) {
            $stream->push($chunk);
        }

        $stream->push("\n@@ -1 +2 @@\n-old\n+next\n@@ -4 +4,0 @@\n-drop\n@@ -5,0 +6 @@\n+last\n");
        self::assertSame([[1, 2], [6, 6]], $stream->finish()[0]->addedLines ?? null);
    }

    #[Test]
    public function itChecksVersionsIndependentlyOfLineCollection(): void
    {
        foreach (["@@ invalid coordinates @@\n+new\n", "@@ -1 +1,2 @@\n-old\n+new\n"] as $body) {
            $bytes = self::WORK . "\0" . self::HEADER . $body;
            $rows = self::metadata($bytes);
            self::assertNotNull($rows);
            self::assertSame(self::NEW, $rows[0]->right?->id);
            self::assertNull($rows[0]->addedLines);
            self::assertNull(self::patch($bytes));
            self::assertNull(self::metadata(rtrim($bytes)));
        }
    }

    #[Test]
    #[DataProvider('badHunks')]
    public function itRefusesBrokenFramingEvenBeforeAnotherHeader(string $body): void
    {
        $prefix = self::WORK . "\0" . self::HEADER . $body;
        self::assertNull(self::patch($prefix));
        self::assertNull(self::patch($prefix . self::HEADER . self::REPLACE));
    }

    /** @return iterable<string, array{string}> */
    public static function badHunks(): iterable
    {
        yield 'missing LF' => [rtrim(self::REPLACE)];
        yield 'unfinished' => ["@@ -1 +1 @@\n-old\n"];
        yield 'overrun' => [self::REPLACE . "+extra\n"];
        yield 'old overlap' => [self::REPLACE . "@@ -1 +2 @@\n-a\n+b\n"];
        yield 'new overlap' => [self::REPLACE . "@@ -2 +1 @@\n-a\n+b\n"];
        yield 'gap mismatch' => ["@@ -1 +2 @@\n-a\n+b\n"];
        yield 'zero start' => ["@@ -0 +0 @@\n-x\n+y\n"];
        yield 'empty hunk' => ["@@ -0,0 +0,0 @@\n"];
        yield 'overflow' => ["@@ -9223372036854775808 +9223372036854775808 @@\n-x\n+y\n"];
        yield 'overflow end' => ["@@ -9223372036854775807,2 +9223372036854775807,2 @@\n-a\n-b\n+c\n+d\n"];
        yield 'combined hunk' => ["@@@ -1 -1 +1 @@@\n-a\n+b\n"];
        yield 'duplicate notice' => [self::REPLACE . str_repeat("\\ No newline at end of file\n", 2)];
        yield 'early notice' => ["@@ -1,2 +1 @@\n-a\n\\ No newline at end of file\n-b\n+c\n"];
        yield 'after notice' => [self::REPLACE . "\\ No newline at end of file\n@@ -2 +2 @@\n-a\n+b\n"];
    }

    #[Test]
    public function itProvesQuotedEditedRenameAndKeepsSpaceSeparatorsDistinct(): void
    {
        $path = "a\t\n\"\\\xc3\xa9.php";
        $quoted = 'a\t\n\"\\\\\303\251.php';
        $raw = self::BOTH . "R097\0{$path}\0a b.php\0";
        $block = "diff --git \"a/{$quoted}\" b/a b.php\nsimilarity index 97%\nrename from \"{$quoted}\"\nrename to a b.php\n"
            . self::INDEX . "--- \"a/{$quoted}\"\n+++ b/a b.php\t\n" . self::REPLACE;
        $result = self::patch($raw . "\0" . $block);
        self::assertNotNull($result);
        self::assertSame($path, $result[0]->left?->path);
        self::assertSame([[1, 1]], $result[0]->addedLines);
    }

    #[Test]
    public function itRequiresAnExactModeOnlyModificationBeforeReusingTheLeftId(): void
    {
        $raw = ':100644 100755 ' . self::OLD . ' ' . self::ZERO . " M\0x\0\0";
        $header = "diff --git a/x b/x\n";
        $modes = "old mode 100644\nnew mode 100755\n";
        $bytes = $raw . $header . $modes;
        foreach ([40, 64] as $width) {
            $id = str_repeat('a', $width);
            $input = str_replace([self::OLD, self::ZERO], [$id, str_repeat('0', $width)], $bytes);
            $rows = self::metadata($input);
            self::assertNotNull($rows);
            self::assertSame($id, $rows[0]->right?->id);
            self::assertNull($rows[0]->addedLines);
            self::assertSame([], self::patch($input)[0]->addedLines ?? null);
        }

        $rename = str_replace("M\0x", "R100\0y\0x", $raw);
        foreach ([
            $raw . $header . "old mode 100644\n",
            $raw . $header . "new mode 100755\n",
            $raw . $header . "new mode 100755\nold mode 100644\n",
            str_replace('100755', '100644', $bytes),
            $bytes . "Binary files a/x and b/x differ\n",
            $bytes . self::INDEX,
            $bytes . self::REPLACE,
            $rename . "diff --git a/y b/x\n" . $modes . "similarity index 100%\nrename from y\nrename to x\n",
        ] as $invalid) {
            $rows = self::metadata($invalid);
            self::assertNotNull($rows);
            self::assertNull($rows[0]->right?->id);
            $lines = self::patch($invalid);
            self::assertNotNull($lines);
            self::assertNull($lines[0]->right?->id);
            self::assertNull($lines[0]->addedLines);
        }
        foreach ([rtrim($bytes), $raw . $header, $bytes . $header . $modes] as $incomplete) {
            self::assertNull(self::metadata($incomplete));
            self::assertNull(self::patch($incomplete));
        }
    }

    #[Test]
    public function itAcceptsReorderedLinesAtFullRenameSimilarity(): void
    {
        foreach ([self::NEW, self::ZERO] as $right) {
            $raw = str_replace(self::NEW, $right, self::BOTH);
            $input = $raw . self::RENAME . self::INDEX . self::REORDER;
            $metadata = self::metadata($input);
            self::assertNotNull($metadata);
            self::assertSame(self::NEW, $metadata[0]->right?->id);
            self::assertNull($metadata[0]->addedLines);
            $rows = self::patch($input);
            self::assertNotNull($rows);
            self::assertSame(100, $rows[0]->score);
            self::assertSame(self::NEW, $rows[0]->right?->id);
            self::assertSame([[2, 2]], $rows[0]->addedLines);
        }
    }

    #[Test]
    public function itRequiresMatchingBlobEvidenceAtFullRenameSimilarity(): void
    {
        $prefix = self::BOTH . self::RENAME;
        $other = str_repeat('c', 40);
        foreach ([
            $prefix,
            str_replace(self::NEW, self::ZERO, $prefix),
            $prefix . self::REORDER,
            $prefix . str_replace(self::OLD, $other, self::INDEX) . self::REORDER,
            $prefix . str_replace(self::NEW, $other, self::INDEX) . self::REORDER,
            str_replace(self::NEW, self::OLD, $prefix . self::INDEX) . self::REORDER,
        ] as $bytes) {
            $metadata = self::metadata($bytes);
            self::assertNotNull($metadata);
            self::assertNull($metadata[0]->right?->id);
            $rows = self::patch($bytes);
            self::assertNotNull($rows);
            self::assertNull($rows[0]->addedLines);
        }
    }

    #[Test]
    public function itWithholdsNewlyKnownRawIdsWhenTheMetadataCannotProveThem(): void
    {
        $raw = self::BOTH . "M\0x\0\0diff --git a/x b/x\n";
        foreach ([self::INDEX . "Binary files a/x and b/x differ\n", "old mode 100644\n", str_replace(self::NEW, self::OLD, self::INDEX) . self::LABELS . self::REPLACE] as $block) {
            $rows = self::metadata($raw . $block);
            self::assertNotNull($rows);
            self::assertNull($rows[0]->right?->id);
        }
    }

    /** @return list<DiffRecord>|null */
    private static function metadata(string $bytes): ?array
    {
        $stream = new DiffStream(true, false, true);
        $stream->push($bytes);

        return $stream->finish();
    }

    #[Test]
    public function itSeparatesMetadataOnlyChangesBinaryAndEmptiedFiles(): void
    {
        $raw = ':100644 100644 ' . self::OLD . ' ' . self::OLD . " R100\0p\0q\0"
            . ':100755 100644 ' . self::OLD . ' ' . self::OLD . " M\0m\0"
            . self::WORK . self::BOTH . "M\0e\0";
        $blocks = "diff --git a/m b/m\nold mode 100755\nnew mode 100644\n"
            . "diff --git a/p b/q\nsimilarity index 100%\nrename from p\nrename to q\n"
            . "diff --git a/x b/x\n" . self::INDEX . "Binary files a/x and b/x differ\n"
            . "diff --git a/e b/e\n" . self::INDEX . "--- a/e\n+++ b/e\n@@ -1 +0,0 @@\n-old\n\\ No newline at end of file\n";
        $result = self::patch($raw . "\0" . $blocks);
        self::assertNotNull($result);
        self::assertSame([[], [], null, []], array_column($result, 'addedLines'));
        self::assertNull($result[2]->right?->id);
    }

    #[Test]
    public function itDistinguishesEmptyAdditionFromTruncatedAndDeletedContent(): void
    {
        $empty = 'e69de29bb2d1d6434b8b29ae775ad8c2e48c5391';
        $add = ':000000 100644 ' . self::ZERO . ' ' . self::ZERO . " A\0new\0";
        $delete = ':100644 000000 ' . self::OLD . ' ' . self::ZERO . " D\0gone\0";
        $block = "diff --git a/new b/new\nnew file mode 100644\nindex " . self::ZERO . "..{$empty}\n";
        $removed = "diff --git a/gone b/gone\ndeleted file mode 100644\nindex " . self::OLD . '..' . self::ZERO
            . "\n--- a/gone\n+++ /dev/null\n@@ -1 +0,0 @@\n-old\n";
        $rows = self::patch($add . $delete . "\0" . $removed . $block);
        self::assertNotNull($rows);
        self::assertSame($empty, $rows[0]->right?->id);
        self::assertSame([[], null], array_column($rows, 'addedLines'));
        self::assertNull($rows[1]->right);

        $unknown = self::patch($add . "\0" . str_replace($empty, self::NEW, $block));
        self::assertNotNull($unknown);
        self::assertNull($unknown[0]->right?->id);
        self::assertNull($unknown[0]->addedLines);
    }

    #[Test]
    public function itRefusesTwoRenamesWithTheSameRenderedHeader(): void
    {
        $raw = self::BOTH . "R097\0a\0b b/c\0" . self::BOTH . "R097\0a b/b\0c\0";
        $bytes = $raw . "\0diff --git a/a b/b b/c\n" . self::INDEX . self::LABELS . self::REPLACE;
        self::assertNull(self::patch($bytes));
        self::assertNull(self::metadata($bytes));
    }

    #[Test]
    public function itRequiresBothTypeHalvesAndKeepsFollowingRowsIndependent(): void
    {
        $raw = ':120000 100644 ' . self::OLD . ' ' . self::ZERO . " T\0link\0"
            . ':160000 160000 ' . self::OLD . ' ' . self::NEW . " M\0sub\0" . self::WORK;
        $delete = "diff --git a/link b/link\ndeleted file mode 120000\nindex " . self::OLD . '..' . self::ZERO
            . "\n--- a/link\n+++ /dev/null\n@@ -1 +0,0 @@\n-target\n\\ No newline at end of file\n";
        $add = "diff --git a/link b/link\nnew file mode 100644\nindex " . self::ZERO . '..' . self::NEW
            . "\n--- /dev/null\n+++ b/link\n@@ -0,0 +1,2 @@\n+a\n+b\n";
        $tail = str_replace(['100644', '/x'], ['160000', '/sub'], self::HEADER) . self::REPLACE . self::HEADER . self::REPLACE;
        $result = self::patch($raw . "\0" . $add . $delete . $tail);
        self::assertNotNull($result);
        self::assertSame([[[1, 2]], null, [[1, 1]]], array_column($result, 'addedLines'));
        self::assertSame(self::NEW, $result[0]->right?->id);
        $metadata = self::metadata($raw . "\0" . $add . $delete . $tail);
        self::assertNotNull($metadata);
        self::assertSame(self::NEW, $metadata[0]->right?->id);
        self::assertNull(self::patch($raw . "\0" . $add . $tail));
        self::assertNull(self::patch($raw . "\0" . $add . $add . $tail));
        self::assertNull(self::metadata($raw . "\0" . $add . $tail));
        self::assertNull(self::metadata($raw . "\0" . $add . $add . $tail));
    }

    #[Test]
    public function itWithholdsTypeChangeMetadataForEitherBinaryHalfAndKeepsNeighbourEvidence(): void
    {
        $delete = "diff --git a/link b/link\ndeleted file mode 120000\nindex " . self::OLD . '..' . self::ZERO . "\n";
        $add = "diff --git a/link b/link\nnew file mode 100644\nindex " . self::ZERO . '..' . self::NEW . "\n";
        $binaryDelete = $delete . "Binary files a/link and /dev/null differ\n";
        $binaryAdd = $add . "Binary files /dev/null and b/link differ\n";
        $textDelete = $delete . "--- a/link\n+++ /dev/null\n@@ -1 +0,0 @@\n-target\n";
        $textAdd = $add . "--- /dev/null\n+++ b/link\n@@ -0,0 +1 @@\n+new\n";

        foreach ([self::ZERO, self::NEW] as $id) {
            $raw = ':120000 100644 ' . self::OLD . ' ' . $id . " T\0link\0" . self::WORK . "\0";
            foreach ([[$binaryDelete . $textAdd, [[1, 1]]], [$textDelete . $binaryAdd, null]] as [$blocks, $expected]) {
                $bytes = $raw . $blocks . self::HEADER . self::REPLACE;
                $metadata = self::metadata($bytes);
                self::assertNotNull($metadata);
                self::assertNotNull($metadata[0]->right);
                self::assertNull($metadata[0]->right->id);
                self::assertSame(self::NEW, $metadata[1]->right?->id);
                self::assertSame([null, null], array_column($metadata, 'addedLines'));

                $lines = self::patch($bytes);
                self::assertNotNull($lines);
                self::assertSame([$expected, [[1, 1]]], array_column($lines, 'addedLines'));
                self::assertSame($expected === null && $id === self::ZERO ? null : self::NEW, $lines[0]->right?->id);
                self::assertSame(self::NEW, $lines[1]->right?->id);
            }
        }
    }

    #[Test]
    public function itIsolatesContradictoryMetadataEvenWithIdenticalBlobs(): void
    {
        $raw = self::WORK . str_replace("\0x\0", "\0y\0", self::WORK);
        $good = str_replace('/x', '/y', self::HEADER) . self::REPLACE;
        $changes = [
            '--- a/x' => '--- a/y',
            '+++ b/x' => '+++ b/y',
            self::OLD => self::NEW,
            ' 100644' => ' 100755',
            " 100644\n" => "\n",
            self::NEW => self::ZERO,
            self::INDEX => '',
            '..' . self::NEW => '..' . str_repeat('b', 64),
            '..' . self::NEW . ' ' => '..' . self::OLD . ' ',
        ];
        foreach ($changes as $from => $to) {
            $bad = str_replace($from, $to, self::HEADER) . self::REPLACE;
            $result = self::patch($raw . "\0" . $good . $bad);
            self::assertNotNull($result);
            self::assertNull($result[0]->right?->id);
            self::assertSame([null, [[1, 1]]], array_column($result, 'addedLines'));
        }

        self::assertNull(self::patch($raw . "\0" . $good . $good));
    }

    /** @return list<DiffRecord>|null */
    private static function patch(string $bytes): ?array
    {
        $stream = new DiffStream(true, true, true);
        foreach (str_split($bytes, 7) as $chunk) {
            $stream->push($chunk);
        }

        return $stream->finish();
    }
}
