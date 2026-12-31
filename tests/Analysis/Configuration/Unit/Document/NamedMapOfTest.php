<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit\Document;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedBareNameInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\DocumentSectionSchemaInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NameVocabulary;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\ScalarForm;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SectionDeclaration;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Document\AuthoredLayer;
use Qualimetrix\Analysis\Configuration\Document\DocumentComposer;
use Qualimetrix\Analysis\Configuration\Document\DocumentSchema;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Analysis\Configuration\Fixtures\Document\SampleDocument;

#[CoversClass(NodeSchema::class)]
#[CoversClass(DocumentComposer::class)]
final class NamedMapOfTest extends TestCase
{
    #[Test]
    public function itSeparatesInvocationPresetsFromImportedPresetsBeforeRemoval(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $local = SampleDocument::preset(['rules' => ['controls' => ['A' => ['warning' => 3]]]]);
        $imported = SampleDocument::preset(['rules' => ['controls' => ['B' => ['warning' => 4]]]]);
        $importer = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml');
        $project = new AuthoredLayer($imported->origin->importedThrough($importer), $imported->root);
        $drop = SampleDocument::file(['rules' => ['controls' => ['A' => false]]]);
        $cli = SampleDocument::cli(['rules' => ['controls' => ['B' => ['warning' => 9]]]], ['rules' => '--rule-opt']);
        $document = DocumentComposer::compose($schema, [$local, $project, $drop, $cli]);
        self::assertSame(['B' => ['warning' => 9]], $document->get('rules', 'controls')?->plain());
        self::assertSame(['B' => ['warning' => 4]], $document->projectPolicy()->get('rules', 'controls')?->plain());
        self::assertTrue($document->removals[0]['effective']);
        self::assertFalse($document->projectPolicy()->removals[0]['effective']);
        self::assertSame([], $document->diagnostics());
        self::assertSame($importer, $document->projectPolicy()->get('rules', 'controls', 'B')?->contributors()[0]->origin->importer());
    }

    #[Test]
    public function itExcludesUnrelatedHistoryOnEitherSideOfALocalWrite(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $add = SampleDocument::file(['other' => ['A' => ['warning' => 2]]]);
        $drop = SampleDocument::file(['other' => ['A' => false]]);
        $cli = SampleDocument::cli(['format' => 'json'], ['format' => '--format']);
        foreach ([[$add, $drop], [$add, $drop, $cli], [$cli, $add, $drop]] as $layers) {
            $document = DocumentComposer::compose($schema, $layers);
            self::assertTrue($document->removals[0]['effective']);
            self::assertSame([], $document->projectPolicy()->removals);
            self::assertSame([], $document->projectPolicy()->origins());
        }
    }

    #[Test]
    public function itReusesTheProjectPrefixAndPreservesEarlierDeletions(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $add = SampleDocument::file(['rules' => ['controls' => ['A' => ['warning' => 2]]]]);
        $drop = SampleDocument::file(['rules' => ['controls' => ['A' => false]]]);
        $format = SampleDocument::cli(['format' => 'json'], ['format' => '--format']);
        $document = DocumentComposer::compose($schema, [$add, $drop, $format]);
        self::assertNull($document->projectPolicy()->get('format'));
        self::assertSame($document->removals, $document->projectPolicy()->removals);
        self::assertCount(1, $document->projectPolicy()->origins());
        $override = SampleDocument::cli(['rules' => ['controls' => ['A' => ['warning' => 9]]]], ['rules' => '--rule-opt']);
        $document = DocumentComposer::compose($schema, [$add, $drop, $override]);
        self::assertNull($document->projectPolicy()->get('rules'));
        self::assertSame($document->removals, $document->projectPolicy()->removals);
        self::assertTrue($document->projectPolicy()->removals[0]['effective']);
    }

    #[Test]
    public function itKeepsTheRemovalFingerprintIndependentOfDeliverySettings(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $add = ['rules' => ['controls' => ['A' => ['warning' => 3]]]];
        $drop = ['rules' => ['controls' => ['A' => false]]];
        $format = ['format' => 'json'];
        $digest = static function (array ...$values) use ($schema): ?string {
            $resolved = DocumentComposer::compose($schema, array_map(static fn(array $layer) => SampleDocument::file($layer), array_values($values)));

            return (new ConfigurationDocument([], AbsolutePath::fromString('/p'), $resolved))->observationFingerprint(1000, 100000);
        };
        $expected = $digest($add, $drop);
        self::assertNotNull($expected);
        self::assertSame($expected, $digest($add + $format, $drop));
        self::assertSame($expected, $digest($add, $drop + $format));
        self::assertSame($expected, $digest($add, $drop, $format));
        self::assertSame($digest($add, $drop, $add), $digest($add + $format, $drop, $add));
    }

    #[Test]
    public function itRemovesOnlyTheNamedRecordAndReAddsItWithFreshWriters(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $first = SampleDocument::preset(['rules' => ['controls' => ['A' => ['warning' => 3], 'B' => ['warning' => 4]]]]);
        $remove = SampleDocument::file(['rules' => ['controls' => ['A' => false, 'B' => null]]]);
        $document = DocumentComposer::compose($schema, [$first, $remove]);
        self::assertSame(['B' => ['warning' => 4]], $document->get('rules', 'controls')?->plain());
        self::assertSame([], $document->diagnostics());
        $again = DocumentComposer::compose($schema, [$first, $remove, $first]);
        self::assertSame(['B', 'A'], array_keys($again->get('rules', 'controls')?->plain() ?? []));
        self::assertSame([2], array_column($again->get('rules', 'controls', 'A')?->contributors() ?? [], 'layerIndex'));
        self::assertTrue($again->removals[0]['effective']);
        self::assertSame(['rules', 'controls', 'A'], $again->removals[0]['path']);
    }

    #[Test]
    public function itRetainsRemovalHistoryWithoutAnEffectiveMap(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $add = SampleDocument::preset(['rules' => ['controls' => ['X' => ['warning' => 1]]]]);
        $remove = SampleDocument::file(['rules' => ['controls' => ['X' => false]]]);
        $document = DocumentComposer::compose($schema, [$remove, $add, $remove, $remove]);
        self::assertNull($document->get('rules'));
        self::assertSame([false, true, false], array_column($document->removals, 'effective'));
        self::assertSame([0, 2, 3], array_column(array_column($document->removals, 'writer'), 'layerIndex'));
        self::assertCount(2, $document->diagnostics());
        self::assertStringContainsString('rules.controls.X', $document->diagnostics()[0]->message);
        self::assertCount(2, $document->origins());
    }

    #[Test]
    public function itKeepsTheBareWritersOfAnEmptiedMapSeparateFromTheNewRecord(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $bare = SampleDocument::file(['rules' => ['controls' => ['A' => null]]], 'bare.yaml');
        $body = SampleDocument::file(['rules' => ['controls' => ['A' => ['warning' => 3]]]], 'body.yaml');
        $drop = SampleDocument::file(['rules' => ['controls' => ['A' => false]]], 'drop.yaml');
        $again = SampleDocument::file(['rules' => ['controls' => ['A' => ['warning' => 4]]]], 'again.yaml');
        foreach ([[$bare, $body], [$body, $bare]] as $layers) {
            $document = DocumentComposer::compose($schema, [...$layers, $drop, $again]);
            self::assertEqualsCanonicalizing(['bare.yaml', 'body.yaml', 'drop.yaml', 'again.yaml'], array_map(static fn($source) => $source->locator(), $document->origins()));
            self::assertSame([3], array_column($document->get('rules', 'controls', 'A')?->contributors() ?? [], 'layerIndex'));
            self::assertSame(['body.yaml'], array_map(static fn($writer) => $writer->origin->locator(), $document->removals[0]['previous']));
        }
    }

    #[Test]
    public function itPreservesNumericNamesBesideAnIneffectiveRemoval(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $document = DocumentComposer::compose($schema, [
            SampleDocument::file(['rules' => ['controls' => ['42' => ['warning' => 7], 'B' => false]]]),
        ]);
        self::assertSame(7, $document->get('rules', 'controls', '42', 'warning')?->plain());
        self::assertCount(1, $document->diagnostics());
    }

    #[Test]
    public function itDropsAnEmptyListWarningWithTheRemovedRecord(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['controls']));
        $add = SampleDocument::preset(['rules' => ['controls' => ['A' => ['items' => ['x']]]]]);
        $empty = SampleDocument::file(['rules' => ['controls' => ['A' => ['items' => []]]]]);
        $drop = SampleDocument::file(['rules' => ['controls' => ['A' => false]]]);
        self::assertCount(1, DocumentComposer::compose($schema, [$add, $empty])->diagnostics());
        self::assertSame([], DocumentComposer::compose($schema, [$add, $empty, $drop, $add])->diagnostics());
    }

    #[Test]
    public function itDoesNotAcceptTrueAsARecordOrRemoval(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        DocumentComposer::compose(self::schema(NameVocabulary::fixed(['controls'])), [
            SampleDocument::file(['rules' => ['controls' => ['X' => true]]]),
        ]);
    }

    #[Test]
    public function itReadsAndMergesEachNameUsingItsOwnSchema(): void
    {
        $schema = self::schema(NameVocabulary::fixed(['alpha', 'beta', 'accumulated', 'replaced']));
        $document = DocumentComposer::compose($schema, [
            SampleDocument::preset(['rules' => [
                'alpha' => ['warning' => 3],
                'beta' => ['enabled' => false],
                'accumulated' => ['old', 'shared'],
                'replaced' => ['old', 'shared'],
            ]]),
            SampleDocument::file(['rules' => [
                'alpha' => ['error' => 5],
                'beta' => ['enabled' => true],
                'accumulated' => ['shared', 'new'],
                'replaced' => ['new'],
            ]]),
        ]);

        self::assertSame(['warning' => 3, 'error' => 5], $document->get('rules', 'alpha')?->plain());
        self::assertSame(['enabled' => true], $document->get('rules', 'beta')?->plain());
        self::assertSame(5, $document->get('rules', 'alpha', 'error')?->plain());
        self::assertSame(true, $document->get('rules', 'beta', 'enabled')?->plain());
        self::assertSame(['old', 'shared', 'new'], $document->get('rules', 'accumulated')?->plain());
        self::assertSame('new', $document->get('rules', 'accumulated', '2')?->plain());
        self::assertSame(['new'], $document->get('rules', 'replaced')?->plain());
        self::assertSame('new', $document->get('rules', 'replaced', '0')?->plain());
        self::assertNull($document->get('rules', 'replaced', '1'));
    }

    #[Test]
    public function itKeepsAUnknownBareNameButRejectsAChildWithoutAnEntrySchema(): void
    {
        $document = DocumentComposer::compose(self::schema(NameVocabulary::predicate(static fn(string $name) => null)), [
            SampleDocument::file(['rules' => ['unknown' => null]]),
        ]);

        self::assertInstanceOf(ResolvedBareNameInterface::class, $document->get('rules', 'unknown'));
        self::assertNull($document->get('rules', 'unwritten'));

        $this->expectException(LogicException::class);
        $document->get('rules', 'unknown', 'enabled');
    }

    #[Test]
    public function itMergesAnUnknownBareNameAcrossLayersWithoutLosingItsWriters(): void
    {
        $document = DocumentComposer::compose(self::schema(NameVocabulary::predicate(static fn(string $name) => null)), [
            SampleDocument::preset(['rules' => ['unknown' => null]]),
            SampleDocument::file(['rules' => ['unknown' => null]]),
        ]);

        $entry = $document->get('rules', 'unknown');
        self::assertInstanceOf(ResolvedBareNameInterface::class, $entry);
        self::assertSame([0, 1], array_map(static fn($writer): int => $writer->layerIndex, $entry->contributors()));
        self::assertSame(['strict', '/p/qmx.yaml'], array_map(static fn($writer): ?string => $writer->origin->locator(), $entry->contributors()));
        self::assertSame([['rules', 'unknown'], ['rules', 'unknown']], array_map(static fn($writer): ?array => $writer->path, $entry->contributors()));
    }

    #[Test]
    public function itRefusesABodyWhoseNameHasNoSchema(): void
    {
        foreach ([['enabled' => true], false] as $body) {
            try {
                DocumentComposer::compose(self::schema(NameVocabulary::predicate(static fn(string $name) => null)), [
                    SampleDocument::file(['rules' => ['unknown' => $body]]),
                ]);
                self::fail('A body needs its name-specific schema.');
            } catch (ConfigurationRefusal $refusal) {
                self::assertSame(['rules', 'unknown'], $refusal->position()?->segments);
                self::assertStringContainsString('No value schema', $refusal->summary());
            }
        }
    }

    #[Test]
    public function itJudgesAFixedNameEvenWhenItsBodyIsNull(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        DocumentComposer::compose(self::schema(NameVocabulary::fixed(['alpha'])), [
            SampleDocument::file(['rules' => ['typo' => null]]),
        ]);
    }

    private static function schema(NameVocabulary $names): DocumentSchema
    {
        $entry = NodeSchema::namedMapOf(
            static fn(string $name): ?NodeSchema => match ($name) {
                'controls' => NodeSchema::namedMap(
                    NodeSchema::map([
                        'warning' => NodeSchema::scalar(ScalarForm::Integer),
                        'items' => NodeSchema::list(NodeSchema::scalar(ScalarForm::String))->withWording(emptyOverrideNotice: 'Check list.'),
                    ]),
                    removalNotice: 'No record to remove.',
                ),
                'alpha' => NodeSchema::map([
                    'warning' => NodeSchema::scalar(ScalarForm::Integer),
                    'error' => NodeSchema::scalar(ScalarForm::Integer),
                ]),
                'beta' => NodeSchema::map(['enabled' => NodeSchema::scalar(ScalarForm::Boolean)]),
                'accumulated' => NodeSchema::set(NodeSchema::scalar(ScalarForm::String)),
                'replaced' => NodeSchema::list(NodeSchema::scalar(ScalarForm::String)),
                default => null,
            },
            $names,
        );

        return new DocumentSchema([new readonly class ($entry) implements DocumentSectionSchemaInterface {
            public function __construct(private NodeSchema $entry) {}

            public function declaration(): SectionDeclaration
            {
                return new SectionDeclaration('rules', $this->entry);
            }
        }, new readonly class implements DocumentSectionSchemaInterface {
            public function declaration(): SectionDeclaration
            {
                return new SectionDeclaration('format', NodeSchema::scalar(ScalarForm::String));
            }
        }, new readonly class implements DocumentSectionSchemaInterface {
            public function declaration(): SectionDeclaration
            {
                return new SectionDeclaration('other', NodeSchema::namedMap(
                    NodeSchema::map(['warning' => NodeSchema::scalar(ScalarForm::Integer)]),
                    removalNotice: 'No record to remove.',
                ));
            }
        }]);
    }
}
