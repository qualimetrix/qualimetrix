<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit\Contract\Document;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\BareElementPolicy;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\IntegerJudgement;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\KeyDictionary;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\LiteralHint;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\MergePolicy;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NameVocabulary;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeCollectionFacts;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeMapFacts;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeScalarFacts;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeWording;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\ScalarForm;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SchemaWordSet;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\Shorthand;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\TextRequirement;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\WordComparison;

#[CoversClass(NodeSchema::class)]
#[CoversClass(MergePolicy::class)]
#[CoversClass(SchemaWordSet::class)]
#[CoversClass(WordComparison::class)]
#[CoversClass(TextRequirement::class)]
#[CoversClass(NodeScalarFacts::class)]
#[CoversClass(NodeMapFacts::class)]
#[CoversClass(NodeCollectionFacts::class)]
#[CoversClass(BareElementPolicy::class)]
#[CoversClass(KeyDictionary::class)]
#[CoversClass(NodeWording::class)]
#[CoversClass(LiteralHint::class)]
final class NodeSchemaTest extends TestCase
{
    #[Test]
    public function itDeclaresOnePolicyPerFactory(): void
    {
        $scalar = NodeSchema::scalar(ScalarForm::String);

        self::assertSame(MergePolicy::LastWriterWins, $scalar->policy);
        self::assertSame(MergePolicy::DeepMerge, NodeSchema::map(['dir' => $scalar])->policy);
        self::assertSame(MergePolicy::Replace, NodeSchema::list(NodeSchema::scalar(ScalarForm::String))->policy);
        self::assertSame(MergePolicy::Accumulate, NodeSchema::set($scalar)->policy);
        self::assertSame(MergePolicy::ByName, NodeSchema::namedMap($scalar)->policy);
        self::assertSame(MergePolicy::PerLayer, NodeSchema::opaque()->policy);
    }

    #[Test]
    public function itKeepsEachPolicyFormAcrossWordingAndJudgeUpdates(): void
    {
        $scalar = NodeSchema::scalar(ScalarForm::Integer)->atLeast(1);
        $opaque = NodeSchema::opaque();
        foreach ([
            [$scalar, 'integer at least 1'],
            [NodeSchema::map(['enabled' => NodeSchema::scalar(ScalarForm::Boolean)])->bareFor('enabled'), 'a map or a boolean for "enabled"'],
            [NodeSchema::list($scalar), 'a list'],
            [NodeSchema::set($scalar)->admittingBareElement(), 'a list or one element'],
            [NodeSchema::namedMap($scalar), 'a map of named entries'],
            [$opaque, 'a value carried per layer'],
        ] as [$schema, $expected]) {
            self::assertSame($expected, $schema->describe());
            $copy = $schema->withWording(description: 'Updated.')->judgedInEachLayer(static function (): void {});
            self::assertSame($expected, $copy->describe());
        }
        self::assertSame($opaque->scalar, $opaque->withWording(hint: 'Choose.')->scalar);
    }

    #[Test]
    public function itKeepsTheElementWhenChangingHowACollectionIsWritten(): void
    {
        $element = NodeSchema::opaque();
        self::assertNull($element->element);
        foreach ([NodeSchema::list($element), NodeSchema::set($element)] as $schema) {
            $copy = $schema->admittingBareElement()->withWording(hint: 'Write one or more.');
            self::assertSame($element, $copy->element);
            self::assertSame(BareElementPolicy::SingleAllowed, $copy->collection?->bareElement);
            self::assertSame(BareElementPolicy::ListOnly, $schema->collection?->bareElement);
        }
    }

    #[Test]
    public function itKeepsFixedEntriesAndResolvesDynamicEntriesOnlyOnDemand(): void
    {
        $entry = NodeSchema::map([]);
        $names = NameVocabulary::fixed(['known']);
        $fixed = NodeSchema::namedMap($entry, $names)->withWording(description: 'Fixed.');
        self::assertSame($entry, $fixed->entry);
        self::assertSame($entry, $fixed->entryForName('known'));
        self::assertNull($fixed->namedEntrySchema);

        $observer = new class {
            /** @var list<string> */
            public array $calls = [];
        };
        $resolve = static function (string $name) use ($observer, $entry): ?NodeSchema {
            $observer->calls[] = $name;

            return $name === 'known' ? $entry : null;
        };
        $judge = static function (): void {};
        $dynamic = NodeSchema::namedMapOf($resolve, $names)->judgedInEachLayer($judge)->withWording(description: 'Dynamic.');
        self::assertSame($names, $dynamic->map->names);
        self::assertSame($judge, $dynamic->layerJudge);
        self::assertSame($resolve, $dynamic->namedEntrySchema);
        self::assertNull($dynamic->entry);
        self::assertCount(0, $observer->calls);
        self::assertSame($entry, $dynamic->entryForName('known'));
        self::assertNull($dynamic->entryForName('unknown'));
        self::assertSame(['known', 'unknown'], $observer->calls);
    }

    #[Test]
    public function itPreservesDeclaredFieldsAndShorthandOrderAcrossMapUpdates(): void
    {
        $fields = ['enabled' => NodeSchema::scalar(ScalarForm::Boolean), 'empty' => NodeSchema::map([])];
        $map = NodeSchema::map($fields, Shorthand::spreading('both', ['enabled', 'empty']));
        $copy = $map->bareFor('enabled')->retiring(['old' => 'Use enabled.'])->withWording(hint: 'Choose.');
        self::assertSame($fields, $copy->fields);
        self::assertSame($map->map->keys, $copy->map->keys);
        self::assertSame(['enabled', 'empty', 'both'], $copy->map->keys->keys());
        self::assertSame('enabled', $copy->map->bareField);
        self::assertSame(['old' => 'Use enabled.'], $copy->map->retiredKeys);
        self::assertNull($map->map->bareField);
        self::assertSame([], $map->map->retiredKeys);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Retired key "both" is still declared.');
        $copy->retiring(['both' => 'Use enabled.']);
    }

    #[Test]
    public function itRequiresAnExclusivelyBooleanBareField(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A bare map value requires a declared boolean field.');
        NodeSchema::map(['enabled' => NodeSchema::scalar(ScalarForm::Boolean, ScalarForm::String)])->bareFor('enabled');
    }

    #[Test]
    public function itAcceptsANestedShorthandAsTheLastSegmentOnly(): void
    {
        $leaf = NodeSchema::map(['limit' => NodeSchema::scalar()], Shorthand::spreading('alias', ['limit']));
        $fields = ['outer' => NodeSchema::map(['inner' => $leaf])];
        $schema = NodeSchema::map($fields, Shorthand::spreading('all', ['outer.inner.alias']));
        self::assertSame(['outer', 'all'], $schema->map->keys->keys());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Shorthand "all" spreads to "outer.inner.alias.limit", which the map does not declare.');
        NodeSchema::map($fields, Shorthand::spreading('all', ['outer.inner.alias.limit']));
    }

    #[Test]
    public function itStopsAtATerminalButChecksTheNextSegmentInsideAnEmptyMap(): void
    {
        $fields = ['terminal' => NodeSchema::opaque(), 'empty' => NodeSchema::map([])];
        try {
            NodeSchema::map($fields, Shorthand::spreading('all', ['terminal.badKey']));
            self::fail('A terminal cannot contain another field.');
        } catch (LogicException $error) {
            self::assertSame('Shorthand "all" spreads to "terminal.badKey", which the map does not declare.', $error->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Schema key "badKey" is not canonical');
        NodeSchema::map($fields, Shorthand::spreading('all', ['empty.badKey']));
    }

    #[Test]
    public function itRefusesToDeclareANonCanonicalKey(): void
    {
        $this->expectException(LogicException::class);

        NodeSchema::map(['failOn' => NodeSchema::scalar()]);
    }

    #[Test]
    public function itRefusesAnIntegerJudgementOnANonIntegerScalar(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('An integer judgement requires a last-writer-wins integer scalar.');

        NodeSchema::scalar(ScalarForm::String)->judgedInEachLayer(new IntegerJudgement(static fn(int $value): ?string => null));
    }

    #[Test]
    public function itRefusesAShorthandSpreadingToAnUndeclaredKey(): void
    {
        $this->expectException(LogicException::class);

        NodeSchema::map(['warning' => NodeSchema::scalar()], Shorthand::spreading('threshold', ['warning', 'error']));
    }

    #[Test]
    public function itRefusesAShorthandThatIsAlsoAKey(): void
    {
        $this->expectException(LogicException::class);

        NodeSchema::map(['threshold' => NodeSchema::scalar(), 'warning' => NodeSchema::scalar()], Shorthand::spreading('threshold', ['warning']));
    }

    #[Test]
    public function itRefusesTwoShorthandsSpreadingToOneKey(): void
    {
        $this->expectException(LogicException::class);

        NodeSchema::map(
            ['warning' => NodeSchema::scalar(), 'error' => NodeSchema::scalar()],
            Shorthand::spreading('threshold', ['warning', 'error']),
            Shorthand::spreading('limit', ['error']),
        );
    }

    #[Test]
    public function itAnnouncesAnEmptyOverrideOnlyOnAReplacedList(): void
    {
        self::assertSame('All rules run.', NodeSchema::list(NodeSchema::scalar(ScalarForm::String))->withWording(emptyOverrideNotice: 'All rules run.')->wording->emptyOverrideNotice);

        $this->expectException(LogicException::class);

        NodeSchema::set(NodeSchema::scalar())->withWording(emptyOverrideNotice: 'never');
    }

    #[Test]
    public function itRefusesTwoHintsForOneLiteral(): void
    {
        $this->expectException(LogicException::class);

        NodeSchema::scalar(ScalarForm::String)->withWording(literalHints: [new LiteralHint('x', 'One.'), new LiteralHint('x', 'Two.')]);
    }

    #[Test]
    public function itKeepsHintsForLiteralsThatDifferOnlyInType(): void
    {
        $hints = [new LiteralHint(false, 'False.'), new LiteralHint('', 'Empty.'), new LiteralHint(0, 'Zero.')];

        self::assertSame($hints, NodeSchema::scalar(ScalarForm::String)->withWording(literalHints: $hints)->wording->literalHints);
    }

    /** @return iterable<string, array{Closure(): NodeSchema}> */
    public static function provideHintsForAcceptedWords(): iterable
    {
        $hint = [new LiteralHint('WARN', 'Never read.')];

        yield 'words, then the hint' => [static fn(): NodeSchema => NodeSchema::scalar(ScalarForm::String)->words(SchemaWordSet::foldingCase('warn'))->withWording(literalHints: $hint)];
        yield 'the hint, then words' => [static fn(): NodeSchema => NodeSchema::scalar(ScalarForm::String)->withWording(literalHints: $hint)->words(SchemaWordSet::foldingCase('warn'))];
    }

    /** @param Closure(): NodeSchema $declare */
    #[Test]
    #[DataProvider('provideHintsForAcceptedWords')]
    public function itRefusesAHintForAWordTheNodeAccepts(Closure $declare): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the node accepts that word');

        $declare();
    }

    #[Test]
    public function itKeepsAHintForAWordOutsideACaseSensitiveVocabulary(): void
    {
        $schema = NodeSchema::scalar(ScalarForm::String)->words(SchemaWordSet::of('warn'))->withWording(literalHints: [new LiteralHint('WARN', 'Lowercase.')]);

        self::assertSame('Lowercase.', $schema->wording->adviceFor('WARN'));
    }

    #[Test]
    public function itAdvisesTheExactLiteralBeforeTheGeneralHint(): void
    {
        $wording = NodeSchema::scalar(ScalarForm::String)->withWording(hint: 'General.', literalHints: [new LiteralHint(false, 'Retired.'), new LiteralHint('1', 'Text one.')])->wording;

        self::assertSame('Retired.', $wording->adviceFor(false));
        self::assertSame('Text one.', $wording->adviceFor('1'));
        self::assertSame('General.', $wording->adviceFor(1));
        self::assertSame('General.', $wording->adviceFor(true));
        self::assertSame('General.', $wording->adviceFor(null));
        self::assertNull(NodeSchema::scalar(ScalarForm::String)->withWording(literalHints: [new LiteralHint(false, 'Retired.')])->wording->adviceFor(true));
    }

    #[Test]
    public function itKeepsEveryDeclarationWhenAHintAndAnEmptyOverrideNoticeAreAdded(): void
    {
        $element = NodeSchema::scalar(ScalarForm::String);
        $literalHints = [new LiteralHint(false, 'Retired.')];
        $hintedThenAnnounced = NodeSchema::list($element)->withWording(hint: 'Quote it.', literalHints: $literalHints)->withWording(emptyOverrideNotice: 'Lifted.');
        $announcedThenHinted = NodeSchema::list($element)->withWording(emptyOverrideNotice: 'Lifted.')->withWording(hint: 'Quote it.', literalHints: $literalHints);

        foreach ([$hintedThenAnnounced, $announcedThenHinted] as $schema) {
            self::assertSame('Quote it.', $schema->wording->hint);
            self::assertSame($literalHints, $schema->wording->literalHints);
            self::assertSame('Lifted.', $schema->wording->emptyOverrideNotice);
            self::assertSame($element, $schema->element);
            self::assertSame(MergePolicy::Replace, $schema->policy);
        }

        $map = NodeSchema::map(['dir' => $element], Shorthand::spreading('all', ['dir']))->withWording(hint: 'Name a kind.');
        self::assertSame(['dir' => $element], $map->fields);
        self::assertCount(1, $map->map->keys->shorthands());
        self::assertSame([ScalarForm::String], $element->withWording(hint: 'x')->scalar->forms);
        self::assertNull($element->wording->hint);
        self::assertSame($literalHints, $hintedThenAnnounced->withWording(hint: 'Another hint.')->wording->literalHints);
        self::assertSame('Quote it.', $hintedThenAnnounced->withWording(literalHints: [])->wording->hint);
    }

    #[Test]
    public function itDescribesTheDeclaredFormAndRetainsItAcrossModifiers(): void
    {
        $word = NodeSchema::scalar(ScalarForm::String)->words(SchemaWordSet::foldingCase('warn', 'error'))->nonEmpty();
        self::assertSame('non-empty string (one of warn, error, case-insensitive)', $word->describe());
        self::assertSame($word->describe(), $word->withWording(hint: 'Choose one.')->describe());
        self::assertSame('integer at least 1', NodeSchema::scalar(ScalarForm::Integer)->atLeast(1)->describe());
        self::assertSame('a list or one element', NodeSchema::list(NodeSchema::scalar(ScalarForm::String))->admittingBareElement()->describe());
        self::assertSame('a map or a boolean for "enabled"', NodeSchema::map([
            'enabled' => NodeSchema::scalar(ScalarForm::Boolean),
        ])->bareFor('enabled')->describe());
    }

    #[Test]
    public function itRetainsBlankWordsInAScalarVocabulary(): void
    {
        $words = SchemaWordSet::of('');
        self::assertTrue($words->contains(''));
        self::assertSame('string (one of )', NodeSchema::scalar(ScalarForm::String)->words($words)->describe());
        self::assertTrue(SchemaWordSet::foldingCase(' ')->contains(' '));
    }

    #[Test]
    public function itDescribesANodeWithoutTouchingItsOtherWording(): void
    {
        $literalHints = [new LiteralHint('x', 'Not x.')];
        $schema = NodeSchema::scalar(ScalarForm::String)->withWording(hint: 'Quote it.', literalHints: $literalHints)->withWording(description: 'A name.');

        self::assertSame('A name.', $schema->wording->description);
        self::assertSame('Quote it.', $schema->wording->hint);
        self::assertSame($literalHints, $schema->wording->literalHints);
        self::assertNull(NodeSchema::scalar()->wording->description);
    }

    /** @return iterable<string, array{Closure(NodeSchema): NodeSchema, NodeSchema}> */
    public static function provideModifiersThatRecomposeTheSchema(): iterable
    {
        $string = NodeSchema::scalar(ScalarForm::String);

        yield 'withWording(hint)' => [static fn(NodeSchema $s): NodeSchema => $s->withWording(hint: 'h'), $string];
        yield 'judgedInEachLayer' => [static fn(NodeSchema $s): NodeSchema => $s->judgedInEachLayer(static function (): void {}), $string];
        yield 'atLeast' => [static fn(NodeSchema $s): NodeSchema => $s->atLeast(1), NodeSchema::scalar(ScalarForm::Integer)];
        yield 'words' => [static fn(NodeSchema $s): NodeSchema => $s->words(SchemaWordSet::foldingCase('a')), $string];
        yield 'nonEmpty' => [static fn(NodeSchema $s): NodeSchema => $s->nonEmpty(), $string];
        yield 'bareFor' => [static fn(NodeSchema $s): NodeSchema => $s->bareFor('enabled'), NodeSchema::map(['enabled' => NodeSchema::scalar(ScalarForm::Boolean)])];
        yield 'retiring' => [static fn(NodeSchema $s): NodeSchema => $s->retiring(['old' => 'Use new.']), NodeSchema::map(['new' => $string])];
        yield 'admittingBareElement' => [static fn(NodeSchema $s): NodeSchema => $s->admittingBareElement(), NodeSchema::list($string)];
        yield 'withWording(emptyOverrideNotice)' => [static fn(NodeSchema $s): NodeSchema => $s->withWording(emptyOverrideNotice: 'n'), NodeSchema::list($string)];
    }

    /** @param Closure(NodeSchema): NodeSchema $modify */
    #[Test]
    #[DataProvider('provideModifiersThatRecomposeTheSchema')]
    public function itRetainsTheDescriptionAcrossEveryModifier(Closure $modify, NodeSchema $schema): void
    {
        self::assertSame('Described.', $modify($schema->withWording(description: 'Described.'))->wording->description);
        self::assertSame('Described.', $modify($schema)->withWording(description: 'Described.')->wording->description);
    }
}
