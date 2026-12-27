<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Expectation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\AnswerVocabulary;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseBuilder;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseNames;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\EntryReader;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\EntrySpot;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\ExpectedAnswers;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\PackageTypes;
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
            self::cases($views, $entry, new EntrySpot('policy.yaml', 3));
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
        yield 'refused' => [['edge' => self::EDGE, 'expect' => 'refused'], '"refused" does not say which rule objects. Expect one of: allowed, unassigned, architecture.layer-violation, architecture.internal-access, architecture.contract-leak.'];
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
        yield 'signature of a class' => [['class' => 'App\A', 'signature' => true, 'expect' => ['roles' => 'domain']], '.signature: use an edge'];
        yield 'signature of a route' => [['edge' => 'A -> B -> C', 'kind' => 'type_hint', 'signature' => false, 'expect' => 'allowed'], '.signature: use an edge'];
        yield 'signature without kind' => [['edge' => self::EDGE, 'signature' => false, 'expect' => 'allowed'], '.signature: use an edge'];
        foreach (['extends', 'new', 'type_reference', ['type_hint', 'docblock'], ['key' => 'type_hint']] as $index => $kind) {
            yield "signature without explicit native kinds {$index}" => [['edge' => self::EDGE, 'kind' => $kind, 'signature' => true, 'expect' => 'allowed'], '.signature: use an edge'];
        }
        foreach ([null, 'false', 1, []] as $index => $value) {
            yield "non-boolean signature {$index}" => [['edge' => self::EDGE, 'kind' => 'property_type', 'signature' => $value, 'expect' => 'allowed'], '.signature: write true or false'];
        }
        yield 'given without facts' => [['edge' => self::EDGE, 'given' => ['App\A' => null], 'expect' => 'allowed'], '.given.App\A: write a map of facts'];
        yield 'given as a list' => [['edge' => self::EDGE, 'given' => ['App\A'], 'expect' => 'allowed'], '.given: write a map of classes'];
        yield 'unknown fact' => [['edge' => self::EDGE, 'given' => ['App\A' => ['uses' => 'App\B']], 'expect' => 'allowed'], 'unknown fact "uses"'];
        yield 'fact without a type' => [['edge' => self::EDGE, 'given' => ['App\A' => ['attributes' => null]], 'expect' => 'allowed'], '.given.App\A.attributes: names no type. Leave "attributes" out, or write {}'];
        yield 'fact with an empty list' => [['edge' => self::EDGE, 'given' => ['App\A' => ['implements' => []]], 'expect' => 'allowed'], '.given.App\A.implements: names no type.'];
        yield 'text of a report as an answer' => [['class' => 'App\A', 'with' => ['answer' => 'architecture.unassigned-class as warning, which "fail_on" lets pass'], 'expect' => ['roles' => '{answer}']], 'is not an answer about a class'];
        yield 'substituted answer of another question' => [['edge' => self::EDGE, 'with' => ['answer' => ['allowed', 'refused']], 'expect' => ['roles' => '{answer}']], '.expect.roles: "refused" does not say'];
        yield 'empty with' => [['edge' => self::EDGE, 'with' => [], 'expect' => 'allowed'], '.with: write a map'];
        yield 'empty value list' => [['edge' => 'App\{bc} -> App\B', 'with' => ['bc' => []], 'expect' => 'allowed'], '.with.bc: the list is empty'];
        yield 'missing value' => [['edge' => 'App\{bc} -> App\{to}', 'with' => ['bc' => 'A'], 'expect' => 'allowed'], 'gives no value for {to}'];
        yield 'missing value in one row' => [['edge' => 'App\{bc} -> App\{to}', 'with' => [['bc' => 'A', 'to' => 'B'], ['bc' => 'A']], 'expect' => 'allowed'], 'gives no value for {to}'];
        yield 'placeholder without with' => [['class' => 'App\{bc}', 'expect' => ['roles' => 'domain']], 'gives no value for {bc}'];
        yield 'unused value' => [['edge' => self::EDGE, 'with' => ['bc' => 'A'], 'expect' => 'allowed'], '{bc} is not used'];
    }

    #[Test]
    public function itMarksEachNativeKindOfAPair(): void
    {
        foreach ([true, false] as $signature) {
            $cases = self::cases(['default'], [
                'edge' => self::EDGE, 'kind' => ['type_hint', 'property_type', 'constant_type'],
                'signature' => $signature, 'expect' => 'architecture.contract-leak',
            ]);
            self::assertCount(3, $cases);
            foreach ($cases as $case) {
                self::assertSame($signature, $case->project->dependencies[$case->asked[0] - 1]->isSignature());
            }
        }
    }

    #[Test]
    public function itKeepsTheOriginalLinkNumbersWhenJudgingOneKindAlone(): void
    {
        $cases = self::cases(['default'], [
            'edge' => self::EDGE, 'kind' => ['new', 'property_type', 'constant_type'], 'expect' => 'allowed',
        ]);
        $project = $cases[0]->project;
        self::assertSame([2, 3], $project->unknownSignatures);
        self::assertSame([], $project->withOnly(1)->unknownSignatures);
        self::assertSame([3], $project->withOnly(3)->unknownSignatures);
    }

    #[Test]
    public function itAcceptsARuleWithoutAViewWhenThereIsOnlyOne(): void
    {
        self::assertSame(['default' => self::REFUSAL], self::cases(['default'], ['edge' => self::EDGE, 'expect' => self::REFUSAL])[0]->expected);
    }

    #[Test]
    public function itJudgesEveryKindUnlessTheEntryNamesSome(): void
    {
        $reader = new EntryReader(new ExpectedAnswers(['default']));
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

    #[Test]
    public function itJudgesAnAnswerAfterItsPlaceholdersAreFilled(): void
    {
        $cases = self::cases(['roles', 'subjects'], [
            'edge' => 'App\{bc} -> App\B',
            'kind' => 'new',
            'with' => [['bc' => 'X', 'answer' => 'allowed'], ['bc' => 'Y', 'answer' => self::REFUSAL]],
            'expect' => ['roles' => '{answer}'],
        ]);

        self::assertSame([['roles' => 'allowed'], ['roles' => self::REFUSAL]], array_column($cases, 'expected'));
        self::assertSame([[], ['default' => self::REFUSAL]], array_column(self::cases(['default'], [
            'edge' => self::EDGE, 'kind' => 'new', 'with' => ['answer' => ['allowed', self::REFUSAL]], 'expect' => '{answer}',
        ]), 'expected'));
    }

    /** Reports tell an interface that extends another from a class with a parent. */
    #[Test]
    public function itMarksWhatAnInterfaceExtends(): void
    {
        $marks = [];
        foreach ([[], ['interface' => true]] as $facts) {
            $case = self::cases(['default'], ['edge' => self::EDGE, 'kind' => 'extends', 'given' => ['App\A' => $facts], 'expect' => 'allowed'])[0];
            $marks[] = $case->project->dependencies[0]->interfaceExtends;
        }

        self::assertSame([false, true], $marks);
    }

    /**
     * @param non-empty-list<string> $views
     *
     * @return list<ExpectationCase>
     */
    private static function cases(array $views, mixed $entry, EntrySpot $spot = new EntrySpot('policy.yaml', 0)): array
    {
        $origin = self::createStub(ClassOriginInterface::class);
        $answers = new ExpectedAnswers($views);
        $packages = new PackageTypes(self::createStub(ExternalSupertypeSourceInterface::class), $origin);

        return iterator_to_array((new CaseBuilder(new CaseNames($packages), $answers))->cases((new EntryReader($answers))->read($entry, $spot)), false);
    }
}
