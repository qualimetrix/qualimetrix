<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Expectation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\AnswerVocabulary;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\EntryReader;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\EntrySpot;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\Placeholders;

#[CoversClass(EntryReader::class)]
#[CoversClass(AnswerVocabulary::class)]
#[CoversClass(Placeholders::class)]
#[CoversClass(EntrySpot::class)]
final class EntryReaderTest extends TestCase
{
    private const string EDGE = 'App\A -> App\B';
    private const string REFUSAL = 'architecture.layer-violation';

    /** @param list<string> $views */
    #[Test]
    #[DataProvider('unreadableEntries')]
    public function itRefusesAnEntryAndNamesThePlace(mixed $entry, string $message, array $views = ['roles', 'subjects']): void
    {
        self::assertNotSame([], $views);
        try {
            (new EntryReader($views))->read($entry, new EntrySpot('policy.yaml', 3));
            self::fail('The entry was accepted.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringStartsWith('policy.yaml [3]', $refusal->summary());
            self::assertStringContainsString($message, $refusal->summary());
        }
    }

    /** @return iterable<string, array{0: mixed, 1: string, 2?: list<string>}> */
    public static function unreadableEntries(): iterable
    {
        yield 'not a map' => ['App\A', 'an entry is a map'];
        yield 'neither question' => [['expect' => 'allowed'], 'either "edge" or "class"'];
        yield 'both questions' => [['edge' => self::EDGE, 'class' => 'App\A', 'expect' => 'allowed'], 'either "edge" or "class"'];
        yield 'unknown key' => [['edge' => self::EDGE, 'expect' => 'allowed', 'view' => 'roles'], 'unknown key "view"'];
        yield 'one class in an edge' => [['edge' => 'App\A', 'expect' => 'allowed'], '.edge: write'];
        yield 'dangling arrow' => [['edge' => 'App\A -> ', 'expect' => 'allowed'], '.edge: write'];
        yield 'no expectation' => [['edge' => self::EDGE], '.expect: write an answer'];
        yield 'refused' => [['edge' => self::EDGE, 'expect' => 'refused'], '"refused" does not say which rule objects. Expect one of: allowed, unassigned, architecture.layer-violation, architecture.internal-access.'];
        yield 'refused in a map' => [['edge' => self::EDGE, 'expect' => ['roles' => 'refused']], '.expect.roles: "refused" does not say'];
        yield 'refused class' => [['class' => 'App\A', 'expect' => ['roles' => 'refused']], 'or a layer name'];
        yield 'direct refusal of a route' => [['edge' => 'App\A -> App\B -> App\C', 'expect' => ['roles' => self::REFUSAL]], 'is not an answer about a route'];
        yield 'route rule for a pair' => [['edge' => self::EDGE, 'expect' => ['roles' => 'architecture.forbidden-reach']], 'is not an answer about an edge'];
        yield 'allowed class' => [['class' => 'App\A', 'expect' => ['roles' => 'allowed']], 'is not an answer about a class'];
        yield 'edge rule for a class' => [['class' => 'App\A', 'expect' => ['roles' => self::REFUSAL]], 'is not an answer about a class'];
        yield 'rule without a view' => [['edge' => self::EDGE, 'expect' => self::REFUSAL], 'the policy has several views'];
        yield 'unknown view' => [['edge' => self::EDGE, 'expect' => ['rolls' => 'allowed']], 'there is no view "rolls". Views: roles, subjects.'];
        yield 'kind of a class' => [['class' => 'App\A', 'kind' => 'new', 'expect' => ['roles' => 'domain']], 'only an "edge" has a kind'];
        yield 'unknown kind' => [['edge' => self::EDGE, 'kind' => 'uses', 'expect' => 'allowed'], 'unknown dependency kind "uses"'];
        yield 'no kinds' => [['edge' => self::EDGE, 'kind' => [], 'expect' => 'allowed'], '.kind: the list is empty'];
        yield 'given without facts' => [['edge' => self::EDGE, 'given' => ['App\A' => null], 'expect' => 'allowed'], '.given.App\A: write a map of facts'];
        yield 'given as a list' => [['edge' => self::EDGE, 'given' => ['App\A'], 'expect' => 'allowed'], '.given: write a map of classes'];
        yield 'unknown fact' => [['edge' => self::EDGE, 'given' => ['App\A' => ['uses' => 'App\B']], 'expect' => 'allowed'], 'unknown fact "uses"'];
        yield 'empty with' => [['edge' => self::EDGE, 'with' => [], 'expect' => 'allowed'], '.with: write a map'];
        yield 'empty value list' => [['edge' => 'App\{bc} -> App\B', 'with' => ['bc' => []], 'expect' => 'allowed'], '.with.bc: the list is empty'];
        yield 'missing value' => [['edge' => 'App\{bc} -> App\{to}', 'with' => ['bc' => 'A'], 'expect' => 'allowed'], 'gives no value for {to}'];
        yield 'missing value in one row' => [['edge' => 'App\{bc} -> App\{to}', 'with' => [['bc' => 'A', 'to' => 'B'], ['bc' => 'A']], 'expect' => 'allowed'], 'gives no value for {to}'];
        yield 'placeholder without with' => [['class' => 'App\{bc}', 'expect' => ['roles' => 'domain']], 'gives no value for {bc}'];
        yield 'unused value' => [['edge' => self::EDGE, 'with' => ['bc' => 'A'], 'expect' => 'allowed'], '{bc} is not used'];
    }

    #[Test]
    public function itAcceptsARuleWithoutAViewWhenThereIsOnlyOne(): void
    {
        $entry = (new EntryReader(['default']))->read(['edge' => self::EDGE, 'expect' => self::REFUSAL], new EntrySpot('policy.yaml', 0));

        self::assertSame(['default' => self::REFUSAL], $entry->expected);
    }

    #[Test]
    public function itJudgesEveryKindUnlessTheEntryNamesSome(): void
    {
        $reader = new EntryReader(['default']);
        $spot = new EntrySpot('policy.yaml', 0);

        self::assertSame(DependencyType::cases(), $reader->read(['edge' => self::EDGE, 'expect' => 'allowed'], $spot)->kinds);
        self::assertSame(
            [DependencyType::New_, DependencyType::Catch_, DependencyType::Instanceof_],
            $reader->read(['edge' => self::EDGE, 'kind' => ['new', 'runtime_check', 'catch'], 'expect' => 'allowed'], $spot)->kinds,
        );
    }

    #[Test]
    public function itMultipliesListsAndAddsUpMaps(): void
    {
        $rows = Placeholders::rows([['bc' => ['A', 'B'], 'to' => ['X', 'Y']], ['bc' => 'C', 'to' => 'Z']], new EntrySpot('policy.yaml', 0));

        self::assertSame([
            ['bc' => 'A', 'to' => 'X'], ['bc' => 'A', 'to' => 'Y'],
            ['bc' => 'B', 'to' => 'X'], ['bc' => 'B', 'to' => 'Y'],
            ['bc' => 'C', 'to' => 'Z'],
        ], $rows);
    }
}
