<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\DocumentSectionSchemaInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NameVocabulary;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\RefusedName;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\ScalarForm;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SectionDeclaration;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\Shorthand;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Document\AuthoredLayer;
use Qualimetrix\Analysis\Configuration\Document\AuthoredNode;
use Qualimetrix\Analysis\Configuration\Document\DocumentComposer;
use Qualimetrix\Analysis\Configuration\Document\DocumentSchema;
use Qualimetrix\Analysis\Configuration\Document\LayerReading;
use Qualimetrix\Analysis\Configuration\Document\NamedEntryReading;
use Qualimetrix\Analysis\Configuration\Document\NameRecognition;
use Qualimetrix\Analysis\Configuration\Document\ShorthandExpansion;

/**
 * One composition names every mistake that can be told without curing another
 * one, and none that is only the shadow of a mistake already named.
 */
#[CoversClass(DocumentComposer::class)]
#[CoversClass(LayerReading::class)]
#[CoversClass(NamedEntryReading::class)]
#[CoversClass(NameRecognition::class)]
#[CoversClass(ShorthandExpansion::class)]
final class IndependentMistakesTest extends TestCase
{
    /**
     * A sole mistake in each place siblings are visited: were it collected and
     * forgotten there, the value would silently be the default.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function provideSoleMistakes(): iterable
    {
        yield 'an unknown key' => [['bogus' => 1], ['bogus']];
        yield 'a value under a key' => [['name' => 5], ['name']];
        yield 'the only key of a nested map' => [['settings' => ['warning' => 'x']], ['settings.warning']];
        yield 'a shorthand' => [['settings' => ['threshold' => 'x']], ['settings.threshold']];
        yield 'the only item of a list' => [['items' => [5]], ['items.0']];
        yield 'an unwritten item of a list' => [['items' => [null]], ['items.0']];
        yield 'the bare element of a list' => [['bare' => 5], ['bare']];
        yield 'a name' => [['named' => ['Bad' => ['size' => 1]]], ['named.Bad']];
        yield 'the body of the only name' => [['named' => ['ok' => ['size' => 'x']]], ['named.ok.size']];
        yield 'a name another node declares' => [['layers' => ['a' => ['size' => 1]], 'allow' => ['ghost' => ['size' => 1]]], ['allow.ghost']];
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideSoleMistakes')]
    public function itNeverLosesASoleMistake(array $document, array $expected): void
    {
        self::assertSame($expected, self::positions(self::refusal([$document])));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function provideSeveralMistakes(): iterable
    {
        yield 'keys and values of one map, in written order' => [
            ['name' => 5, 'bogus' => 1, 'other' => 2, 'settings' => 'x'],
            ['name', 'bogus', 'other', 'settings'],
        ];
        yield 'full keys, then shorthands' => [
            ['settings' => ['threshold' => 'x', 'warning' => 'y', 'limit' => 'z']],
            ['settings.warning', 'settings.threshold', 'settings.limit'],
        ];
        yield 'items of one list' => [['items' => ['a', 5, null, 6]], ['items.1', 'items.2', 'items.3']];
        yield 'names and their bodies' => [
            ['named' => ['Bad' => ['size' => 'x'], 'ok' => ['size' => 'x', 'more' => 1], 'Worse' => null]],
            ['named.Bad', 'named.ok.size', 'named.ok.more', 'named.Worse'],
        ];
        yield 'names another node declares' => [
            ['layers' => ['a' => ['size' => 1]], 'allow' => ['ghost' => null, 'a' => null, 'phantom' => null]],
            ['allow.ghost', 'allow.phantom'],
        ];
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideSeveralMistakes')]
    public function itNamesEveryIndependentMistakeOnce(array $document, array $expected): void
    {
        self::assertSame($expected, self::positions(self::refusal([$document])));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function provideShadows(): iterable
    {
        yield 'the judgement of a list that lost an item' => [['judged' => ['a', 5]], ['judged.1']];
        yield 'an item left empty by its refused key' => [['maps' => [['bogus' => 1]]], ['maps.0.bogus']];
        yield 'names judged against a node that was refused' => [
            ['layers' => ['a' => ['size' => 'x']], 'allow' => ['ghost' => null]],
            ['layers.a.size'],
        ];
        yield 'what is written under a refused key' => [['bogus' => ['settings' => 'x']], ['bogus']];
        yield 'one shorthand spread over two refused targets' => [['settings' => ['threshold' => 'x']], ['settings.threshold']];
        yield 'a shorthand beside its refused target' => [['settings' => ['warning' => 'x', 'threshold' => 1]], ['settings.warning']];
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideShadows')]
    public function itDoesNotNameTheShadowOfAMistake(array $document, array $expected): void
    {
        self::assertSame($expected, self::positions(self::refusal([$document])));
    }

    #[Test]
    public function itStillRunsTheJudgementOfAListReadWhole(): void
    {
        $refusal = self::refusal([['judged' => ['a']]]);

        self::assertSame('The judged list is refused whatever it holds.', $refusal->summary());
        self::assertSame([], $refusal->further());
    }

    #[Test]
    public function itNamesTheMistakesOfEveryLayerWithTheirOwnSources(): void
    {
        $refusal = self::refusal([['name' => 5], ['bogus' => 1], ['name' => 5]]);

        self::assertSame(['name', 'bogus', 'name'], self::positions($refusal));
        self::assertSame(
            ['layer-0.yaml', 'layer-1.yaml', 'layer-2.yaml'],
            array_map(static fn(ConfigurationRefusal $one): ?string => $one->sources()[0]->locator(), [$refusal, ...$refusal->further()]),
        );
    }

    #[Test]
    public function itNamesARetiredRootKeyBesideTheOthers(): void
    {
        $refusal = self::refusal([['exclude_paths' => ['src'], 'name' => 5, 'excludeNamespaces' => []]]);

        self::assertSame(['exclude_paths', 'name', 'excludeNamespaces'], self::positions($refusal));
        self::assertStringContainsString('use "suppress_paths"', $refusal->summary());
    }

    /** @param list<array<string, mixed>> $documents lowest precedence first */
    private static function refusal(array $documents): ConfigurationRefusal
    {
        $layers = [];
        foreach ($documents as $index => $document) {
            $layers[] = new AuthoredLayer(
                ConfigurationOrigin::of(ConfigurationSource::ConfigFile, \sprintf('layer-%d.yaml', $index)),
                AuthoredNode::fromPlain($document),
            );
        }

        try {
            DocumentComposer::compose(self::schema(), $layers);
        } catch (ConfigurationRefusal $refusal) {
            return $refusal;
        }

        self::fail('The document was accepted.');
    }

    /** @return list<string> */
    private static function positions(ConfigurationRefusal $refusal): array
    {
        return array_map(
            static fn(ConfigurationRefusal $one): string => implode('.', $one->position()->segments ?? ['(none)']),
            [$refusal, ...$refusal->further()],
        );
    }

    private static function schema(): DocumentSchema
    {
        $integer = NodeSchema::scalar(ScalarForm::Integer);
        $text = NodeSchema::scalar(ScalarForm::String);
        $body = NodeSchema::map(['size' => $integer]);

        return new DocumentSchema([
            self::section('name', $text),
            self::section('settings', NodeSchema::map(
                ['warning' => $integer, 'error' => $integer, 'cap' => $integer],
                Shorthand::spreading('threshold', ['warning', 'error']),
                Shorthand::spreading('limit', ['cap']),
            )),
            self::section('items', NodeSchema::list($text)),
            self::section('bare', NodeSchema::list($text)->admittingBareElement()),
            self::section('maps', NodeSchema::list($body)),
            self::section('judged', NodeSchema::list($text)->judgedInEachLayer(
                static fn(ResolvedValueInterface $value): never => $value->refuse('The judged list is refused whatever it holds.'),
            )),
            self::section('named', NodeSchema::namedMap($body, NameVocabulary::closed(
                ['ok'],
                static fn(string $name): RefusedName => RefusedName::open(\sprintf('Name "%s" is not declared.', $name)),
            ))),
            self::section('layers', NodeSchema::namedMap($body)),
            self::section('allow', NodeSchema::namedMap($body, NameVocabulary::fromSibling('layers', static fn(mixed $layers): array => \is_array($layers) ? array_map('strval', array_keys($layers)) : []))),
        ]);
    }

    private static function section(string $key, NodeSchema $schema): DocumentSectionSchemaInterface
    {
        return new readonly class ($key, $schema) implements DocumentSectionSchemaInterface {
            public function __construct(private string $key, private NodeSchema $schema) {}

            public function declaration(): SectionDeclaration
            {
                return new SectionDeclaration($this->key, $this->schema);
            }
        };
    }
}
