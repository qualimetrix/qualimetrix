<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Core\Ast\ParseException;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationKey;
use Qualimetrix\Core\Symbol\FileDeclarationIndex;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use RuntimeException;
use SplFileInfo;
use WeakReference;

#[CoversClass(DeclarationTraversal::class)]
final class DeclarationTraversalTest extends TestCase
{
    #[Test]
    public function itNumbersDuplicateSitesAndKeepsIsolatedDeclarationsFromAbsentSources(): void
    {
        $file = self::missingFile();
        $path = RelativePath::fromString('old/Types.php');
        $traversal = new DeclarationTraversal(new PhpFileParser(), new DependencyVisitor(DocumentedTypeSyntaxFactory::create()), new DeclarationRegistrarFactory());
        $facts = $traversal->traverse($file, <<<'PHP'
            <?php
            namespace App;
            use Vendor\Base as ParentType;
            class A {}
            class A extends ParentType {}
            interface Alone {}
            PHP, $path);

        self::assertSame([
            'declaration:class:App\A@old/Types.php',
            'declaration:class:App\A@old/Types.php#1',
            'declaration:class:App\Alone@old/Types.php',
        ], array_map(static fn($fact): string => $fact->declaration->toCanonical(), $facts['declarations']));
        self::assertCount(1, $facts['dependencies']);
        $edge = $facts['dependencies'][0];
        self::assertEquals($facts['declarations'][1]->declaration, $edge->source);
        self::assertSame('Vendor\Base', $edge->targetLogical()->toString());
        self::assertEquals($path, $edge->location->file());
        self::assertSame(5, $edge->location->line());

        $empty = $traversal->traverse($file, '', $path);
        self::assertSame([], $empty['dependencies']);
        self::assertSame([], $empty['declarations']);
    }

    #[Test]
    public function itRegistersBeforeTheParticipantAndRestartsAfterAnInterruptedVisit(): void
    {
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $participant = self::createStub(DependencyTraversalParticipantInterface::class);
        $indices = [];
        $participant->method('beginFile')->willReturnCallback(
            static function (RelativePath $path, FileDeclarationIndex $index) use ($visitor, &$indices): void {
                $indices[] = $index;
                $visitor->beginFile($path, $index);
            },
        );
        $participant->method('beforeTraverse')->willReturnCallback(static function () use (&$indices): null {
            self::assertNotEmpty($indices);
            $index = $indices[array_key_last($indices)];
            $key = DeclarationKey::forLogical(SymbolPath::forClass('', 'A'));
            self::assertSame(1, $index->ordinalOf($key, 1000)->value);

            return null;
        });
        $participant->method('enterNode')->willReturnCallback(static function (Node $node) use ($visitor): ?int {
            $result = $visitor->enterNode($node);
            if ($node instanceof Class_ && $node->name?->toString() === 'Interrupt') {
                throw new RuntimeException('Interrupted after collecting an edge');
            }

            return $result;
        });
        $participant->method('leaveNode')->willReturnCallback($visitor->leaveNode(...));
        $participant->method('dependencies')->willReturnCallback($visitor->dependencies(...));
        $participant->method('classLikeDeclarations')->willReturnCallback($visitor->classLikeDeclarations(...));
        $traversal = new DeclarationTraversal(new PhpFileParser(), $participant, new DeclarationRegistrarFactory());
        $file = self::missingFile();
        try {
            $traversal->traverse($file, '<?php class A extends B {} class Interrupt {}', RelativePath::fromString('First.php'));
            self::fail('Expected the participant failure to propagate');
        } catch (RuntimeException $error) {
            self::assertSame('Interrupted after collecting an edge', $error->getMessage());
        }
        self::assertCount(1, $visitor->dependencies());

        $facts = $traversal->traverse($file, '<?php    class A {}', RelativePath::fromString('Next.php'));
        self::assertNotSame($indices[0], $indices[1]);
        self::assertSame([], $facts['dependencies']);
        self::assertCount(1, $facts['declarations']);
        self::assertSame('declaration:class:A@Next.php', $facts['declarations'][0]->declaration->toCanonical());
    }

    #[Test]
    public function itReleasesTheParserAndParticipantWithTheTraversalEvenWhenFactsSurvive(): void
    {
        $parser = new PhpFileParser();
        $participant = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $parserRef = WeakReference::create($parser);
        $participantRef = WeakReference::create($participant);
        $traversal = new DeclarationTraversal($parser, $participant, new DeclarationRegistrarFactory());
        $facts = $traversal->traverse(self::missingFile(), '<?php class A extends B {}', RelativePath::fromString('A.php'));
        unset($parser, $participant, $traversal);

        self::assertNull($parserRef->get());
        self::assertNull($participantRef->get());
        self::assertCount(1, $facts['dependencies']);
    }

    #[Test]
    public function itReleasesThePreviousFileStateAfterAParseFailure(): void
    {
        $parser = new PhpFileParser();
        $participant = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $parserRef = WeakReference::create($parser);
        $participantRef = WeakReference::create($participant);
        $traversal = new DeclarationTraversal($parser, $participant, new DeclarationRegistrarFactory());
        $file = self::missingFile();
        $traversal->traverse($file, '<?php class A extends B {}', RelativePath::fromString('A.php'));
        $edgeRef = WeakReference::create($participant->dependencies()[0]);
        try {
            $traversal->traverse($file, '<?php broken', RelativePath::fromString('Broken.php'));
            self::fail('Expected a parse failure');
        } catch (ParseException $error) {
            self::assertSame($file->getPathname(), $error->filePath->value());
        }
        unset($error, $parser, $participant, $traversal);

        self::assertNull($parserRef->get());
        self::assertNull($participantRef->get());
        self::assertNull($edgeRef->get());
    }

    private static function missingFile(): SplFileInfo
    {
        return new SplFileInfo(rtrim(sys_get_temp_dir(), '/') . '/qmx-absent-' . bin2hex(random_bytes(8)) . '/Diagnostic.php');
    }
}
