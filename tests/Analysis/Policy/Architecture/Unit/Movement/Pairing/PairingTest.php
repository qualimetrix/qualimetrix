<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Movement\Pairing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\DeclarationIndex;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\Pairing;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingBasis;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingOrigin;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingResult;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(Pairing::class)]
#[CoversClass(DeclarationIndex::class)]
#[CoversClass(PairingResult::class)]
final class PairingTest extends TestCase
{
    #[Test]
    public function itUsesDeclaredNamesAcrossSwappedFilesBeforeRenameHintsAndRetainsBothKinds(): void
    {
        $a = self::fact('App\Alpha', 'old/one.php');
        $b = self::fact('App\Beta', 'old/two.php');
        $alpha = self::fact('APP\ALPHA', 'two.php', ClassType::Interface_)
            ->withLogicalClass(new LogicalClassPath(SymbolPath::fromClassFqn('Graph\Other')));
        $beta = self::fact('App\Beta', 'one.php');
        $result = Pairing::between([$b, $a], [$beta, $alpha], [
            'one.php' => $a->declaration->file,
            'two.php' => $b->declaration->file,
        ]);

        self::assertTrue($result->available());
        self::assertSame(['folded-fqn' => 2], $result->counts);
        self::assertSame([$alpha, $beta], array_column($result->entries, 'head'));
        self::assertSame([$a, $b], array_column($result->entries, 'base'));
        self::assertSame(PairingOrigin::Direct, $result->entries[0]->origin);
    }

    #[Test]
    public function itReservesANameEvenWhenTheRenameDestinationIsVisitedFirst(): void
    {
        $old = self::fact('Old', 'old.php');
        $other = self::fact('Other', 'new.php');
        $kept = self::fact('Old', 'split.php');
        $result = Pairing::between([$old], [$other, $kept], [
            'new.php' => RelativePath::fromString('old.php'),
            'split.php' => null,
        ]);

        self::assertSame([$old, null], array_column($result->entries, 'base'));
        self::assertSame(PairingBasis::AmbiguousRename, $result->entries[1]->basis);
    }

    #[Test]
    public function itInfersARenameOnlyForAnUnusedSameKindSingleton(): void
    {
        foreach (ClassType::cases() as $kind) {
            $old = self::fact('Old', "a\xff.php", $kind);
            $new = self::fact('NewName', "b#\n.php", $kind);
            $result = Pairing::between([$old], [$new], ["b#\n.php" => $old->declaration->file]);
            $entry = $result->entries[0];
            self::assertSame(PairingBasis::SingleDeclarationRename, $entry->basis);
            self::assertFalse($entry->basis->uncertain());
            self::assertSame($old, $entry->base);
            self::assertSame($new, $entry->head);
            self::assertSame(PairingOrigin::Direct, $entry->origin);
        }
    }

    #[Test]
    public function itDoesNotZipTheLastUnmatchedDeclarationsAfterANameMatch(): void
    {
        $old = self::fact('A', 'a.php');
        $new = self::fact('B', 'b.php');
        $kept = self::fact('Keep', 'a.php');
        $moved = self::fact('Keep', 'b.php');
        $changed = ['b.php' => $old->declaration->file];
        foreach ([
            [[$old, $kept], [$new, $moved]],
            [[$old, $kept], [$new]],
            [[$old], [$new, $moved]],
            [[], [$new]],
        ] as [$base, $head]) {
            $result = Pairing::between($base, $head, $changed);
            self::assertSame(PairingBasis::AmbiguousRename, $result->entries[0]->basis);
            self::assertNull($result->entries[0]->base);
        }
    }

    #[Test]
    public function itNeverReusesOneRenameSource(): void
    {
        $old = self::fact('A', 'a.php');
        $head = [self::fact('B', 'b.php'), self::fact('C', 'c.php')];
        $result = Pairing::between([$old], $head, [
            'b.php' => $old->declaration->file,
            'c.php' => $old->declaration->file,
        ]);
        self::assertSame(['ambiguous-rename' => 2], $result->counts);
    }

    #[Test]
    public function itSeparatesUncertaintyFromNewDeclarationsAndIndirectPairs(): void
    {
        $kept = self::fact('A', 'same.php');
        $old = self::fact('B', 'old.php', ClassType::Enum_);
        $head = [
            self::fact('Z', 'outside.php'),
            self::fact('Y', 'in.php'),
            self::fact('X', 'new.php'),
            self::fact('C', 'copy.php'),
            $kept,
        ];
        $result = Pairing::between([$old, $kept], $head, [
            'new.php' => $old->declaration->file,
            'copy.php' => null,
            'in.php' => false,
        ]);

        self::assertTrue($result->available());
        self::assertSame(PairingOrigin::Indirect, $result->entries[0]->origin);
        self::assertSame(PairingOrigin::Direct, $result->entries[1]->origin);
        self::assertSame([
            PairingBasis::FoldedFqn,
            PairingBasis::NewDeclaration,
            PairingBasis::ChangedRenameKind,
            PairingBasis::BoundaryImport,
            PairingBasis::UnmatchedUnchanged,
        ], array_column($result->entries, 'basis'));
        foreach ($result->entries as $i => $entry) {
            self::assertSame($i >= 2, $entry->basis->uncertain());
        }
    }

    #[Test]
    public function itTreatsSplitsAndRewritesWithoutRenameAsOrdinaryChanges(): void
    {
        $a = self::fact('Left\A', 'same.php');
        $b = self::fact('B', 'same.php');
        $result = Pairing::between([$a, $b], [
            self::fact('Right\A', 'same.php'),
            self::fact('B', 'split.php'),
            self::fact('C', 'split.php'),
        ], ['same.php' => null, 'split.php' => null]);

        self::assertSame([$b, null, null], array_column($result->entries, 'base'));
        self::assertSame(['folded-fqn' => 1, 'new-declaration' => 2], $result->counts);
    }

    #[Test]
    public function itRefusesCaseOnlyCollisionsAndSeparateOrdinalsIndependently(): void
    {
        $first = self::fact('App\One', 'one.php');
        $second = self::fact('app\ONE', 'other.php');
        $repeat = self::fact('App\One', 'one.php', rank: 1);
        self::assertFalse(Pairing::between([$first, $second], [], [])->available());
        self::assertFalse(Pairing::between([], [$first, $repeat], [])->available());
    }

    #[Test]
    public function itHasNoHeadUnitsForDeletedDeclarationsOrEmptyFiles(): void
    {
        $result = Pairing::between([self::fact('Gone', 'gone.php')], [], ['empty.php' => null]);
        self::assertTrue($result->available());
        self::assertSame([], $result->entries);
        self::assertSame([], $result->counts);
    }

    /** @return iterable<string, array{int, int}> */
    public static function duplicateSides(): iterable
    {
        yield 'base only' => [12, 0];
        yield 'head only' => [0, 12];
        yield 'both sides' => [12, 12];
    }

    #[Test]
    #[DataProvider('duplicateSides')]
    public function itRefusesTheWholeComparisonWithBoundedStableSamples(int $baseCount, int $headCount): void
    {
        $facts = [self::fact('Unaffected', 'safe.php')];
        for ($i = 0; $i < 12; ++$i) {
            $facts[] = self::fact('A' . $i, 'same.php');
            $facts[] = self::fact('A' . $i, 'same.php', rank: 1);
            $facts[] = self::fact('a' . $i, 'different.php', ClassType::Trait_);
        }

        $base = $baseCount > 0 ? $facts : [$facts[0]];
        $head = $headCount > 0 ? $facts : [$facts[0]];
        $result = Pairing::between($base, $head, []);
        $reversed = Pairing::between(array_reverse($base), array_reverse($head), []);
        self::assertFalse($result->available());
        self::assertSame([], $result->entries);
        self::assertSame($baseCount, $result->baseDuplicates);
        self::assertSame($headCount, $result->headDuplicates);
        self::assertCount(min(10, $baseCount), $result->baseSamples);
        self::assertCount(min(10, $headCount), $result->headSamples);
        self::assertSame($result->baseSamples, $reversed->baseSamples);
        self::assertSame($result->headSamples, $reversed->headSamples);
    }

    private static function fact(string $name, string $file, ClassType $type = ClassType::Class_, int $rank = 0): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(
            SymbolPath::fromClassFqn($name),
            RelativePath::fromString($file),
            DeclarationOrdinal::fromRank($rank),
        );

        return ClassLikeDeclaration::of($path, $type, false, false);
    }
}
