<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Run\Collection\CollectionPhaseFold;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Analysis\Run\FileSetInspection\FileSetSourceRecheck;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(CollectionPhaseFold::class)]
final class CollectionPhaseFoldTest extends TestCase
{
    #[Test]
    public function itCannotAttachProofToAFileThatFailedCollection(): void
    {
        $fold = new CollectionPhaseFold();
        $fold->absorb(FileProcessingResult::failure(RelativePath::fromString('A.php'), 'failed'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('outside successful collection');
        $fold->output()->withVersionMatches(['A.php' => new MatchedSourceVersion('foreign', true, false)]);
    }

    #[Test]
    public function itRefusesAWorkerMatchForAnotherVersion(): void
    {
        $version = self::createStub(SourceVersionInterface::class);
        $version->method('key')->willReturn('requested');
        $fold = new CollectionPhaseFold(['A.php' => $version]);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unexpected version returned for A.php');
        $fold->absorb(FileProcessingResult::success(
            RelativePath::fromString('A.php'),
            new SuccessfulFileProcessing(new MetricBag(), []),
            matchedVersion: new MatchedSourceVersion('foreign', true, false),
        ));
    }

    #[Test]
    public function itRetainsCollectionProofWhenIndependentLineEvidenceIsLost(): void
    {
        $version = $this->createMock(SourceVersionInterface::class);
        $version->method('key')->willReturn('requested');
        $version->expects(self::once())->method('matches')->with('edited')->willReturn(false);
        $versions = ['A.php' => $version, 'B.php' => $version];
        $fold = new CollectionPhaseFold($versions);
        foreach (array_keys($versions) as $path) {
            $fold->absorb(FileProcessingResult::success(
                RelativePath::fromString($path),
                new SuccessfulFileProcessing(new MetricBag(), []),
                matchedVersion: new MatchedSourceVersion('requested', $path === 'A.php', false),
            ));
        }
        $output = $fold->output();
        $recheck = new FileSetSourceRecheck($versions, $output->versionMatches);
        self::assertSame(['A.php' => 'requested'], $recheck->remaining());
        $recheck->observe('B.php', 'incompatible');
        $recheck->observe('A.php', 'edited');
        $recheck->observe('A.php', 'restored');
        self::assertSame([], $recheck->remaining());
        self::assertSame(['A.php', 'B.php'], array_keys($output->versionMatches));
    }

    #[Test]
    public function itFoldsClassLikeDeclarationsInFileArrivalOrder(): void
    {
        $first = $this->declaration('App\\First', 'src/First.php');
        $second = $this->declaration('App\\Second', 'src/Second.php');
        $fold = new CollectionPhaseFold();
        $fold->absorb(FileProcessingResult::success(
            RelativePath::fromString('src/First.php'),
            new SuccessfulFileProcessing(new MetricBag(), classLikeDeclarations: [$first]),
        ));
        $fold->absorb(FileProcessingResult::success(
            RelativePath::fromString('src/Second.php'),
            new SuccessfulFileProcessing(new MetricBag(), classLikeDeclarations: [$second]),
        ));

        self::assertSame([$first, $second], $fold->output()->classLikeDeclarations);
    }

    private function declaration(string $fqn, string $file): ClassLikeDeclaration
    {
        return ClassLikeDeclaration::of(
            DeclarationPath::of(
                SymbolPath::fromClassFqn($fqn),
                RelativePath::fromString($file),
                DeclarationOrdinal::fromRank(0),
            ),
            ClassType::Class_,
            false,
            false,
        );
    }
}
