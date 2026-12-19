<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use ReflectionClass;

#[CoversClass(FileProcessingResult::class)]
final class FileProcessingResultTest extends TestCase
{
    #[Test]
    public function itRequiresBothOwnersEvenForAnEmptyDeclarationFile(): void
    {
        $file = RelativePath::fromString('Empty.php');
        $bag = (new MetricBag())->withEntry(TraitCompositionOwner::FILE_COMPLETION, ['owner' => 'cohesion', 'file' => $file->value()]);
        $result = FileProcessingResult::success($file, new SuccessfulFileProcessing($bag, []), CollectionMode::Declarations);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Incomplete collection evidence for Empty.php');
        $result->assertMode(CollectionMode::Declarations);
    }

    #[Test]
    public function itRefusesAFullReplacementDuringDeclarationCollection(): void
    {
        $file = RelativePath::fromString('Empty.php');
        $result = FileProcessingResult::success($file, new SuccessfulFileProcessing(new MetricBag(), []));
        $this->expectException(LogicException::class);
        $result->assertMode(CollectionMode::Declarations);
    }

    #[Test]
    public function itCreatesSuccessResult(): void
    {
        $fileBag = MetricBag::fromArray(['size.loc' => 100]);
        $filePath = RelativePath::fromString('path/to/file.php');

        $result = FileProcessingResult::success(
            filePath: $filePath,
            payload: new SuccessfulFileProcessing(fileBag: $fileBag, classLikeDeclarations: []),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame('path/to/file.php', $result->filePath->value());
        self::assertSame($fileBag, $result->fileBag());
        self::assertSame([], $result->callableMetrics());
        self::assertSame([], $result->classMetrics());
    }

    #[Test]
    public function itCarriesClassLikeDeclarationsFromTheSuccessfulPayload(): void
    {
        $declaration = ClassLikeDeclaration::of(
            DeclarationPath::of(
                SymbolPath::fromClassFqn('App\\Subject'),
                RelativePath::fromString('src/Subject.php'),
                DeclarationOrdinal::fromRank(0),
            ),
            ClassType::Class_,
            true,
            false,
        );
        $result = FileProcessingResult::success(
            RelativePath::fromString('src/Subject.php'),
            new SuccessfulFileProcessing(new MetricBag(), classLikeDeclarations: [$declaration]),
        );

        self::assertSame([$declaration], $result->classLikeDeclarations());
    }

    #[Test]
    public function itCreatesSuccessResultWithMethodMetrics(): void
    {
        $fileBag = MetricBag::fromArray(['size.loc' => 100]);
        $symbolPath = SymbolPath::forMethod('App', 'Service', 'doSomething');
        $methodBag = MetricBag::fromArray(['complexity.ccn' => 5]);

        $callableMetrics = [new CallableWithMetrics(
            DeclarationPath::of($symbolPath, RelativePath::fromString('path/to/file.php'), DeclarationOrdinal::fromRank(0)),
            0,
            CallableKind::Method,
            null,
            null,
            DeclarationPath::of(SymbolPath::forClass('App', 'Service'), DeclarationPath::of($symbolPath, RelativePath::fromString('path/to/file.php'), DeclarationOrdinal::fromRank(0))->file, DeclarationOrdinal::fromRank(0)),
            $methodBag,
        )];

        $result = FileProcessingResult::success(
            filePath: RelativePath::fromString('path/to/file.php'),
            payload: new SuccessfulFileProcessing(
                fileBag: $fileBag,
                classLikeDeclarations: [],
                callableMetrics: $callableMetrics,
            ),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame($callableMetrics, $result->callableMetrics());
    }

    #[Test]
    public function itCreatesSuccessResultWithClassMetrics(): void
    {
        $fileBag = MetricBag::fromArray(['size.loc' => 100]);
        $symbolPath = SymbolPath::forClass('App', 'Service');
        $classBag = MetricBag::fromArray(['complexity.wmc' => 15]);

        $classMetrics = [
            'declaration:class:App\\Service@path/to/file.php#1' => [
                'subject' => \Qualimetrix\Core\Symbol\MetricSubject::declaration(DeclarationPath::of($symbolPath, RelativePath::fromString('path/to/file.php'), DeclarationOrdinal::fromRank(1))),
                'metrics' => $classBag,
                'line' => 5,
                'start' => 16,
            ],
        ];

        $result = FileProcessingResult::success(
            filePath: RelativePath::fromString('path/to/file.php'),
            payload: new SuccessfulFileProcessing(
                fileBag: $fileBag,
                classLikeDeclarations: [],
                classMetrics: $classMetrics,
            ),
        );

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->classMetrics());
        self::assertArrayHasKey('declaration:class:App\\Service@path/to/file.php#1', $result->classMetrics());
    }

    #[Test]
    public function itCreatesFailureResult(): void
    {
        $result = FileProcessingResult::failure(
            filePath: RelativePath::fromString('path/to/invalid.php'),
            error: 'Syntax error on line 10',
            kind: FileProcessingFailureKind::Parse,
        );

        self::assertFalse($result->isSuccessful());
        self::assertSame('path/to/invalid.php', $result->filePath->value());
        self::assertSame('Syntax error on line 10', $result->error());
        self::assertSame(FileProcessingFailureKind::Parse, $result->failureKind());
    }

    #[Test]
    public function itRejectsPartialOrDualTerminalStates(): void
    {
        $filePath = RelativePath::fromString('path/to/file.php');
        $success = new SuccessfulFileProcessing(new MetricBag(), classLikeDeclarations: []);
        $reflection = new ReflectionClass(FileProcessingResult::class);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);

        $invalidTerminals = [
            [null, null, null],
            [null, FileProcessingFailureKind::Processing, null],
            [null, null, 'error'],
            [$success, FileProcessingFailureKind::Processing, null],
            [$success, null, 'error'],
            [$success, FileProcessingFailureKind::Processing, 'error'],
        ];

        foreach ($invalidTerminals as [$payload, $kind, $error]) {
            $result = $reflection->newInstanceWithoutConstructor();

            try {
                $constructor->invoke($result, $filePath, $payload, $kind, $error);
                self::fail('Expected every incomplete or dual terminal tuple to be rejected.');
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
