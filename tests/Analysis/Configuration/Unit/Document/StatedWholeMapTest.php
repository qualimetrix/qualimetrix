<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit\Document;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\DocumentSectionSchemaInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\ScalarForm;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SectionDeclaration;
use Qualimetrix\Analysis\Configuration\Document\DocumentComposer;
use Qualimetrix\Analysis\Configuration\Document\DocumentSchema;
use Qualimetrix\Tests\Analysis\Configuration\Fixtures\Document\SampleDocument;

/** A named map a bare scalar may state whole. */
#[CoversClass(NodeSchema::class)]
#[CoversClass(DocumentComposer::class)]
final class StatedWholeMapTest extends TestCase
{
    #[Test]
    public function itReadsABareScalarAsTheDeclaredEntryAtTheAuthoredPath(): void
    {
        $document = DocumentComposer::compose(self::schema(), [SampleDocument::file(['limits' => 'low'])]);

        self::assertSame(['base' => 'low'], $document->get('limits')?->plain());
        self::assertSame(['limits'], $document->get('limits', 'base')?->contributors()[0]->path);
    }

    #[Test]
    public function itMergesAMapOverABareScalarEntryByEntry(): void
    {
        $document = DocumentComposer::compose(self::schema(), [
            SampleDocument::preset(['limits' => 'low']),
            SampleDocument::file(['limits' => ['exact' => 'high']]),
        ]);

        self::assertSame(['base' => 'low', 'exact' => 'high'], $document->get('limits')?->plain());
    }

    #[Test]
    public function itKeepsEveryLowerEntryUnderAMapThatWritesTheDeclaredEntry(): void
    {
        $document = DocumentComposer::compose(self::schema(), [
            SampleDocument::preset(['limits' => ['exact' => 'high']]),
            SampleDocument::file(['limits' => ['base' => 'low']]),
        ]);

        self::assertSame(['exact' => 'high', 'base' => 'low'], $document->get('limits')?->plain());
    }

    #[Test]
    public function itDropsEveryLowerEntryUnderABareScalar(): void
    {
        $document = DocumentComposer::compose(self::schema(), [
            SampleDocument::preset(['limits' => ['base' => 'high', 'exact' => 'high']]),
            SampleDocument::file(['limits' => 'low']),
        ]);

        self::assertSame(['base' => 'low'], $document->get('limits')?->plain());
        self::assertSame([1], array_map(static fn(Provenance $writer): int => $writer->layerIndex, $document->get('limits')->contributors()));
    }

    #[Test]
    public function itMergesAMapOverABareScalarThatDroppedALowerMap(): void
    {
        $document = DocumentComposer::compose(self::schema(), [
            SampleDocument::preset(['limits' => ['exact' => 'high']]),
            SampleDocument::file(['limits' => 'low']),
            SampleDocument::file(['limits' => ['other' => 'high']]),
        ]);

        self::assertSame(['base' => 'low', 'other' => 'high'], $document->get('limits')?->plain());
    }

    #[Test]
    public function itRefusesTheDeclarationOnAnythingButAMapOfScalars(): void
    {
        $this->expectException(LogicException::class);

        NodeSchema::namedMap(NodeSchema::list(NodeSchema::scalar(ScalarForm::String)), wholeEntry: 'base');
    }

    private static function schema(): DocumentSchema
    {
        return new DocumentSchema([new class implements DocumentSectionSchemaInterface {
            public function declaration(): SectionDeclaration
            {
                return new SectionDeclaration('limits', NodeSchema::namedMap(NodeSchema::scalar(ScalarForm::String), wholeEntry: 'base'));
            }
        }]);
    }
}
