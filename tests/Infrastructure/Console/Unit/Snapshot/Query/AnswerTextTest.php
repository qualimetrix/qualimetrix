<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\Snapshot\Query;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\DiffText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\GraphText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\LinkText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\PlainText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\ReachText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\AssignmentText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\ExplanationText;

#[CoversClass(AssignmentText::class)]
#[CoversClass(DiffText::class)]
#[CoversClass(ExplanationText::class)]
#[CoversClass(GraphText::class)]
#[CoversClass(LinkText::class)]
#[CoversClass(PlainText::class)]
#[CoversClass(ReachText::class)]
final class AnswerTextTest extends TestCase
{
    private const array NONE = ['items' => [], 'omitted' => 0];
    private const array CERTAIN = ['uncertain' => false, 'provisional' => false];
    private const string UNCERTAIN = 'Uncertain: some layer assignments are undecided; their classes appear under every possible layer.';
    private const string UNCOUNTED = 'Uncertain: links of classes with an undecided layer are not counted. Counts may be low and cycles may be missing.';
    private const string PROVISIONAL = 'Provisional: some template layers rest on undecided bindings.';

    #[Test]
    #[DataProvider('names')]
    public function itPrintsOnlyUnambiguousTerminalSafeNamesBare(string $name, string $expected): void
    {
        self::assertSame($expected, PlainText::name($name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'class' => ['App\Orders\Refund', 'App\Orders\Refund'];
        yield 'Cyrillic' => ['App\Заказ', 'App\Заказ'];
        yield 'global namespace' => ['(global)', '(global)'];
        yield 'literal percent' => ['App\%80', 'App\%80'];
        yield 'invalid UTF-8' => ["App\\\x80", '{"%":"App\\\\%80"}'];
        yield 'empty' => ['', '""'];
        yield 'space' => ['src/My File.php', '"src/My File.php"'];
        yield 'missing-layer note' => ['(no layer)', '"(no layer)"'];
        yield 'comma' => ['a,b', '"a,b"'];
        yield 'quote' => ['a"b', '"a\"b"'];
        yield 'line feed' => ["a\nb", '"a\nb"'];
        yield 'escape' => ["a\x1b[31m", '"a\u001b[31m"'];
        yield 'delete' => ["a\x7f", '"a\u007f"'];
        yield 'C1 control' => ["a\u{9b}", '"a\u009b"'];
        yield 'no-break space' => ["a\u{a0}b", '"a\u00a0b"'];
        yield 'line separator' => ["a\u{2028}b", '"a\u2028b"'];
        yield 'zero width space' => ["a\u{200b}b", '"a\u200bb"'];
        yield 'bidirectional override' => ["a\u{202e}b", '"a\u202eb"'];
    }

    #[Test]
    public function itJoinsSitesOfOneLinkWithoutDroppingRepeatsOrMixingNotes(): void
    {
        self::assertSame([
            'A -> B  a.php:1 new, 1 new, 2 docblock',
            'A -> B  other.php:1 new',
            'A -> C  a.php:3 new  uncertain  provisional',
            self::UNCERTAIN,
            self::PROVISIONAL,
        ], self::lines(GraphText::edges([
            'items' => [
                self::link('A', 'B', 1), self::link('A', 'B', 1), self::link('A', 'B', 2, 'docblock'),
                self::link('A', 'B', 1, file: 'other.php'),
                self::link('A', 'C', 3) + ['uncertain' => true, 'provisional' => true],
            ],
            'omitted' => 0, 'uncertain' => true, 'provisional' => true,
        ])));
        self::assertSame(
            ['No links.', 'Truncated: links omitted 3; use --limit=3.'],
            self::lines(GraphText::edges(['items' => [], 'omitted' => 3] + self::CERTAIN)),
        );
    }

    #[Test]
    public function itStatesGroupsDepthAndEveryTruncatedNeighborList(): void
    {
        $member = ['class' => 'A', 'depth' => 2, 'sites' => [self::link('A', 'B', 1)], 'omitted' => 4];
        $answer = ['items' => [['name' => null, 'members' => [$member], 'omitted' => 2]], 'omitted' => 1];
        self::assertSame([
            '(no layer)',
            '  A -> B  a.php:1 new  depth 2',
            '    Truncated: sites omitted 4; use --limit=5.',
            '  Truncated: classes omitted 2; use --limit=3.',
            'Truncated: groups omitted 1; use --limit=2.',
            self::UNCERTAIN,
        ], self::lines(GraphText::neighbors($answer + ['uncertain' => true, 'provisional' => false], 'dependents')));
        $flat = ['items' => [['name' => 'A', 'members' => [['depth' => 1, 'omitted' => 0] + $member], 'omitted' => 0]], 'omitted' => 1];
        self::assertSame(
            ['A -> B  a.php:1 new', 'Truncated: classes omitted 1; use --limit=2.'],
            self::lines(GraphText::neighbors($flat, 'dependents')),
        );
        self::assertSame(['No dependents.'], self::lines(GraphText::neighbors(self::NONE, 'dependents')));
        self::assertSame(['No dependencies.'], self::lines(GraphText::neighbors(self::NONE, 'dependencies')));
    }

    #[Test]
    public function itSeparatesAMissingPathFromAnEmptyOneAndNamesTheLimitsForMore(): void
    {
        $exact = ['lowerBound' => false];
        self::assertSame(['No path.'], self::lines(GraphText::paths(self::NONE + $exact)));
        self::assertSame([
            'A -> A  0 steps',
            'A -> B  a.php:1 new',
            'A -> D  3 steps',
            '  A -> B  a.php:1 new',
            '  B -> C  a.php:2 implementation',
            '  Truncated: steps omitted 1; use --limit=3.',
            'Truncated: paths omitted 2; use --max-paths=5 --limit=5.',
        ], self::lines(GraphText::paths(['items' => [
            ['from' => 'A', 'to' => 'A', 'steps' => [], 'omitted' => 0],
            ['from' => 'A', 'to' => 'B', 'steps' => [self::link('A', 'B', 1)], 'omitted' => 0],
            ['from' => 'A', 'to' => 'D', 'steps' => [self::link('A', 'B', 1), self::link('B', 'C', 2, 'implementation')], 'omitted' => 1],
        ], 'omitted' => 2] + $exact)));
        self::assertSame(
            ['No path.', 'Truncated: paths omitted at least 9.'],
            self::lines(GraphText::paths(['items' => [], 'omitted' => 9, 'lowerBound' => true])),
        );
    }

    #[Test]
    public function itAdvisesALimitThatKeepsEveryStepOfALongPath(): void
    {
        $path = ['from' => 'A', 'to' => 'D', 'steps' => [self::link('A', 'B', 1), self::link('B', 'C', 2)], 'omitted' => 5];
        $lines = self::lines(GraphText::paths(['items' => [$path], 'omitted' => 1, 'lowerBound' => false]));
        self::assertSame('  Truncated: steps omitted 5; use --limit=7.', $lines[3]);
        self::assertSame('Truncated: paths omitted 1; use --max-paths=2 --limit=7.', $lines[4]);
    }

    #[Test]
    public function itStatesTheScopeAndLimitsOfAProposal(): void
    {
        $answer = [
            'cutScope' => 'unmarked_observed', 'member' => 'a', 'excludedReferences' => 0,
            'excluded' => self::NONE, 'uncertain' => true, 'provisional' => true,
        ];
        $noCycle = self::lines(GraphText::cycles($answer + ['component' => null, 'outcome' => 'no_cycle']));
        self::assertContains('No observed group cycle containing a.', $noCycle);
        self::assertContains(self::UNCOUNTED, $noCycle);
        self::assertContains(self::PROVISIONAL, $noCycle);
        $answer['component'] = ['members' => ['a', 'b'], 'omitted' => 0];
        self::assertContains('Nothing to propose: no cycle remains after excluding marked references.', self::lines(GraphText::cycles(
            $answer + ['outcome' => 'nothing_to_propose'],
        )));
        $lines = self::lines(GraphText::cycles($answer + [
            'outcome' => 'proposed', 'cut' => self::NONE, 'cost' => ['classPairs' => 3, 'references' => 4],
            'minimality' => 'not_proven', 'lowerBound' => ['classPairs' => 2, 'references' => 7], 'restorationComplete' => false,
        ]));
        self::assertContains('Lower bound: pairs 2, references 7 at equal pair count.', $lines);
        self::assertContains('Restoration budget exhausted; redundant cuts may remain.', $lines);
    }

    #[Test]
    public function itLabelsTheCutPreviewWhenOnlyKindsAreMissing(): void
    {
        $direction = [
            'from' => 'a', 'to' => 'b', 'classPairs' => 1, 'references' => 3, 'example' => self::link('A', 'B', 1),
            'kinds' => ['new', 'static_call'], 'kindsOmitted' => 1,
        ];
        $answer = [
            'cutScope' => 'unmarked_observed', 'member' => 'a', 'component' => ['members' => ['a', 'b'], 'omitted' => 0],
            'outcome' => 'proposed', 'excludedReferences' => 0, 'excluded' => self::NONE,
            'cost' => ['classPairs' => 1, 'references' => 3], 'minimality' => 'proven',
            'cut' => ['items' => [$direction], 'omitted' => 0],
        ] + self::CERTAIN;
        $preview = self::lines(GraphText::cycles($answer));
        self::assertContains('Proposed cut (incomplete preview):', $preview);
        self::assertContains('    Truncated: kinds omitted 1; use --limit=3.', $preview);
        $answer['cut']['items'][0]['kinds'][] = 'type_hint';
        $answer['cut']['items'][0]['kindsOmitted'] = 0;
        self::assertContains('Proposed cut:', self::lines(GraphText::cycles($answer)));
        $answer['cut']['omitted'] = 1;
        self::assertContains('Proposed cut (incomplete preview):', self::lines(GraphText::cycles($answer)));
    }

    #[Test]
    public function itCountsHiddenCycleMembersAndWarnsAboutUncountedLinks(): void
    {
        self::assertSame(['No cycles.'], self::lines(GraphText::cycles(self::NONE + self::CERTAIN)));
        self::assertSame([
            'Cycle of 3: a, b',
            '  Truncated: members omitted 1; use --limit=3.',
            'Truncated: cycles omitted 1; use --limit=2.',
            self::UNCOUNTED,
            self::PROVISIONAL,
        ], self::lines(GraphText::cycles([
            'items' => [['members' => ['a', 'b'], 'omitted' => 1]], 'omitted' => 1, 'uncertain' => true, 'provisional' => true,
        ])));
    }

    #[Test]
    public function itDescribesGroupLinksAndEverythingTheirCountsLeaveOut(): void
    {
        $crossing = ['from' => 'a', 'to' => 'b', 'classPairs' => 2, 'references' => 3, 'example' => self::link('A', 'B', 1)];
        $directions = ['items' => [$crossing], 'omitted' => 4];
        self::assertSame([
            'Cycle of 2: a, b',
            '  a -> b  pairs 2, references 3  A -> B  a.php:1 new',
            '  Truncated: directions omitted 4; use --limit=5.',
        ], self::lines(GraphText::cycles(['items' => [['members' => ['a', 'b'], 'omitted' => 0, 'crossings' => $directions]], 'omitted' => 0] + self::CERTAIN)));
        self::assertSame([
            'a -> b  pairs 2, references 3  A -> B  a.php:1 new',
            'Truncated: directions omitted 4; use --limit=5.',
            'References to external classes, not counted: 7.',
            'Classes without an established layer, links not counted: 1.',
            self::UNCOUNTED,
        ], self::lines(GraphText::matrix([
            'crossings' => $directions, 'externalReferences' => 7, 'unassignedClasses' => 1, 'uncertain' => true, 'provisional' => false,
        ])));
        self::assertSame(['No links between groups.'], self::lines(GraphText::matrix([
            'crossings' => self::NONE, 'externalReferences' => 0, 'unassignedClasses' => 0,
        ] + self::CERTAIN)));
    }

    /**
     * @param array<string,mixed> $answer
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('consumerAnswers')]
    public function itNamesTheCauseOfEveryConsumerGap(array $answer, array $expected): void
    {
        $lines = self::lines(ReachText::consumers($answer + [
            'class' => 'T', 'by' => 'entry-point', 'transitive' => false, 'limitations' => 'Static only.',
        ] + self::NONE));
        self::assertSame($expected, $lines);
    }

    /** @return iterable<string, array{array<string,mixed>, list<string>}> */
    public static function consumerAnswers(): iterable
    {
        $head = 'Consumers of T by entry-point, direct.';
        $entries = static fn(int $roots, int $possible): string => "Entry points: $roots proven. Possible consumers: $possible.";
        yield 'proven absence' => [
            ['gap' => false, 'provenRoots' => 1, 'possibleConsumers' => 0],
            [$head, $entries(1, 0), 'No consumers found.', 'Static only.'],
        ];
        yield 'no roots' => [
            ['gap' => true, 'provenRoots' => 0, 'possibleConsumers' => 2],
            [$head, $entries(0, 2), 'Gap: no entry point is proven.', 'No consumers found.', 'Static only.'],
        ];
        yield 'possible consumers' => [
            ['gap' => true, 'provenRoots' => 1, 'possibleConsumers' => 2],
            [$head, $entries(1, 2), 'Gap: possible consumers are counted, not listed.', 'No consumers found.', 'Static only.'],
        ];
        yield 'incomplete collection' => [
            ['gap' => true, 'by' => 'class'],
            ['Consumers of T by class, direct.', 'Gap: collection is incomplete.', 'No consumers found.', 'Static only.'],
        ];
        $row = ['name' => 'A', 'groups' => [null], 'uncertain' => true, 'provisional' => false];
        yield 'grouped rows' => [
            ['gap' => false, 'by' => 'view:roles', 'transitive' => true, 'uncertain' => true, 'provisional' => false, 'omitted' => 1, 'items' => [
                ['steps' => [self::link('A', 'T', 1)]] + $row,
                ['steps' => [self::link('A', 'B', 1), self::link('B', 'T', 2)], 'groups' => ['x', 'y']] + $row,
            ]],
            [
                'Consumers of T by view:roles, transitive.',
                'A -> T  a.php:1 new  in (no layer)  uncertain',
                'A  2 steps  in x, y  uncertain',
                '  A -> B  a.php:1 new',
                '  B -> T  a.php:2 new',
                'Truncated: classes omitted 1; use --limit=3.',
                'Static only.',
                self::UNCERTAIN,
            ],
        ];
    }

    #[Test]
    public function itClaimsAnEmptyUnreachedListOnlyWithoutAGap(): void
    {
        $base = [
            'evidence' => 'Unreached.', 'view' => null, 'gap' => false, 'provenRoots' => 1, 'possibleRoots' => 0,
            'uncertainDeclarations' => 0, 'limitations' => 'Static only.', 'omittedSites' => 0,
        ] + self::NONE;
        $status = static fn(array $change): string => self::lines(ReachText::unreached($change + $base))[2];
        self::assertSame('No unreached declarations.', $status([]));
        self::assertSame('List withheld: no entry point is proven.', $status(['gap' => true, 'provenRoots' => 0]));
        self::assertSame('List withheld: collection is incomplete.', $status(['gap' => true]));
        self::assertSame(
            'Gap: uncertain declarations may be reached from possible entry points and are not listed.',
            $status(['gap' => true, 'uncertainDeclarations' => 3]),
        );
        self::assertSame([
            'Unreached.',
            'Entry points: 1 proven, 0 possible. Uncertain declarations: 0.',
            'Unreached declarations:',
            'A  a.php:1, "b c.php":2  in x',
            'B  (sites not shown)  in (no layer)',
            'Truncated: sites omitted 1; use --limit=3.',
            'Static only.',
        ], self::lines(ReachText::unreached(['omittedSites' => 1, 'items' => [
            ['name' => 'A', 'groups' => ['x'], 'sites' => [['file' => 'a.php', 'line' => 1], ['file' => 'b c.php', 'line' => 2]]],
            ['name' => 'B', 'groups' => [null], 'sites' => []],
        ]] + $base)));
    }

    #[Test]
    public function itReportsMissingNamesViewsAndLayersSeparately(): void
    {
        $answer = static fn(bool $hasViews): array => self::lines(AssignmentText::answer(['hasViews' => $hasViews, 'assignments' => self::NONE]));
        self::assertSame(['No views declared.'], $answer(false));
        self::assertSame(['No observed names.'], $answer(true));
        $row = self::assignment(['hasLayers' => false, 'provisional' => true]);
        self::assertSame(['  roles  (no layer)  view declares no layers  provisional'], self::lines(AssignmentText::row($row)));
        self::assertSame(
            ['A', '  roles  (no layer)', 'No layers to explain.'],
            self::lines(ExplanationText::answer(['assignment' => self::assignment([]), 'emptyTemplates' => self::NONE, 'absorbedBindings' => self::NONE, 'layers' => self::NONE])),
        );
    }

    #[Test]
    public function itKeepsEveryDoubtTruncationAndTheOrderOfCompetingMatches(): void
    {
        $match = static fn(string $layer, int $position): array => [
            'layer' => $layer, 'position' => $position,
            'criteria' => ['items' => [['kind' => 'pattern', 'value' => $layer . '\**']], 'omitted' => 0],
        ];
        $names = static fn(string $name): array => ['items' => [$name], 'omitted' => 1];
        $first = $match('a', 0);
        $first['criteria']['omitted'] = 2;
        self::assertSame([
            '  roles  a  pattern a\**  (Truncated: criteria omitted 2; use --limit=3)',
            '    first established layer: b',
            '    also matches b  pattern b\**  position 1',
            '    Truncated: other matches omitted 1; use --limit=2.',
            '    also matches c  pattern c\**  position 2  shadowed by b',
            '    Truncated: shadowed matches omitted 1; use --limit=2.',
            '    undecided layers: u', '    Truncated: undecided layers omitted 1; use --limit=2.',
            '    possible owners: p', '    Truncated: possible owners omitted 1; use --limit=2.',
            '    chain stops at: s', '    Truncated: chain stops at omitted 1; use --limit=2.',
            '    unanswered excludes: q', '    Truncated: unanswered excludes omitted 1; use --limit=2.',
            '    excluded from: e', '    Truncated: excluded from omitted 1; use --limit=2.',
        ], self::lines(AssignmentText::row(self::assignment([
            'assigned' => $first, 'firstEstablished' => 'b', 'shadowedBy' => 'b',
            'contendingMatches' => ['items' => [$match('b', 1)], 'omitted' => 1],
            'shadowed' => ['items' => [$match('c', 2) + ['exemption' => null]], 'omitted' => 1],
            'undecided' => $names('u'), 'contenders' => $names('p'), 'chainStopsAt' => $names('s'),
            'unansweredExcludes' => $names('q'), 'excluded' => $names('e'),
        ]))));
    }

    #[Test]
    public function itNamesEveryLayerATemplateDidNotCreate(): void
    {
        self::assertSame([
            'Layer not created: Shared-domain  from {bc}-domain  classes taken by shared, legacy',
            '  Truncated: owners omitted 1; use --limit=3.',
            'Truncated: layers not created omitted 2; use --limit=3.',
            'No layers to explain.',
        ], \array_slice(self::lines(ExplanationText::answer([
            'assignment' => self::assignment([]), 'emptyTemplates' => self::NONE, 'layers' => self::NONE,
            'absorbedBindings' => ['items' => [
                ['name' => 'Shared-domain', 'template' => '{bc}-domain', 'takenBy' => ['items' => ['shared', 'legacy'], 'omitted' => 1]],
            ], 'omitted' => 2],
        ])), 2));
    }

    #[Test]
    public function itStatesUndecidedCriteriaHiddenByTheLimitAndDeclarationNotes(): void
    {
        $layer = [
            'layer' => 'orders-domain', 'declaration' => '{bc}-domain', 'lifecycle' => 'Pending',
            'matched' => false, 'matchedCriteria' => self::NONE, 'excluded' => false, 'undecided' => true,
            'positive' => 'Undecidable', 'positiveMode' => 'all',
            'positiveCriteria' => ['matched' => ['items' => [['kind' => 'suffix', 'value' => 'X']], 'omitted' => 0], 'undecidable' => ['items' => ['extends'], 'omitted' => 0]],
            'exclusion' => null, 'exclusionMode' => null, 'exclusionCriteria' => null, 'exclusionApplied' => false,
            'exposed' => true, 'exposureDeclared' => false, 'exposures' => self::NONE,
            'alternatives' => ['items' => [['side' => 'positive', 'kind' => 'pattern', 'position' => 0, 'value' => 'P', 'outcome' => 'DoesNotMatch']], 'omitted' => 2],
        ];
        $answer = static fn(array $layer): array => \array_slice(self::lines(ExplanationText::answer([
            'assignment' => self::assignment([]), 'emptyTemplates' => ['items' => ['{x}'], 'omitted' => 0], 'absorbedBindings' => self::NONE,
            'layers' => ['items' => [$layer], 'omitted' => 0],
        ])), 2);
        self::assertSame([
            'Templates without a layer: {x}',
            'orders-domain  from {bc}-domain  pending  undecided',
            '  membership (all) undecided: does not match pattern P; also matches suffix X; also undecided extends',
            '  Truncated: criteria omitted 2; use --limit=3.',
        ], $answer($layer));
        $layer['alternatives']['items'] = [];
        $layer['positiveCriteria'] = ['matched' => self::NONE, 'undecidable' => self::NONE];
        self::assertSame('  membership (all) undecided: (criteria not shown)', $answer($layer)[2]);
    }

    /**
     * @param array<string,mixed> $row
     */
    #[Test]
    #[DataProvider('changedFacts')]
    public function itPrintsEveryChangedFactOnOneSignedLine(string $section, array $row, string $expected): void
    {
        $changes = ['added' => [$row], 'removed' => [$row], 'omitted' => ['added' => 2, 'removed' => 0]];
        $lines = self::lines(DiffText::answer(self::comparison([$section => $changes])));
        self::assertSame(['- ' . $expected, '+ ' . $expected], \array_slice($lines, 2, 2));
        self::assertMatchesRegularExpression('/\ATruncated: added [a-z ]+ omitted 2; use --limit=3\.\z/', $lines[4]);
        self::assertCount(5, $lines);
        self::assertStringNotContainsString('\\\\', implode("\n", $lines));
    }

    /** @return iterable<string, array{string, array<string,mixed>, string}> */
    public static function changedFacts(): iterable
    {
        $edge = [
            'source' => 'App\A', 'target' => 'App\C', 'kind' => 'type_hint', 'file' => 'src/A.php', 'ordinal' => 0, 'line' => 1,
            'shape' => null, 'attributeSite' => null, 'nestedAnonymous' => false, 'interfaceExtends' => false,
        ];
        yield 'dependency' => ['dependencies', $edge, 'App\A -> App\C  src/A.php:1 type_hint'];
        yield 'dependency of a single type' => ['dependencies', ['shape' => 'single'] + $edge, 'App\A -> App\C  src/A.php:1 type_hint'];
        yield 'dependency without a line' => ['dependencies', ['line' => null] + $edge, 'App\A -> App\C  src/A.php type_hint'];
        yield 'dependency with every note' => ['dependencies', [
            'shape' => 'nullable', 'attributeSite' => 'property', 'nestedAnonymous' => true, 'interfaceExtends' => true, 'ordinal' => 1,
        ] + $edge, 'App\A -> App\C  src/A.php:1 type_hint  shape nullable  attribute on property  in anonymous class  between interfaces  declaration #1'];
        $class = ['name' => 'App\A', 'kind' => 'class', 'file' => 'src/A.php', 'ordinal' => 0, 'line' => 3, 'declaresToString' => false, 'aliasesTraitMethodAsToString' => false];
        yield 'declaration' => ['declarations', $class, 'class App\A  src/A.php:3'];
        yield 'declaration with every note' => [
            'declarations',
            ['ordinal' => 2, 'declaresToString' => true, 'aliasesTraitMethodAsToString' => true] + $class,
            'class App\A  src/A.php:3  declares __toString  aliases __toString  declaration #2',
        ];
        yield 'node' => ['nodes', ['name' => 'Lib\Base', 'status' => 'unresolved'], 'node Lib\Base  unresolved'];
        yield 'file' => ['coverage', ['file' => 'src/A.php', 'status' => 'analyzed', 'failure' => null], 'file src/A.php  analyzed'];
        yield 'failed file' => ['coverage', ['file' => 'src/A.php', 'status' => 'failed', 'failure' => 'parse'], 'file src/A.php  failed  parse'];
        $field = ['view' => 'default', 'layer' => null, 'field' => 'coverage', 'value' => 'error'];
        yield 'policy' => ['policy', $field, 'policy default  coverage = error'];
        yield 'policy of a layer' => ['policy', ['layer' => 'orders', 'field' => 'entries[0].patterns[0]', 'value' => 'App\Orders'] + $field, 'policy default  layer orders  entries[0].patterns[0] = App\Orders'];
        yield 'boolean' => ['policy', ['value' => true] + $field, 'policy default  coverage = true'];
        yield 'text that reads as a boolean' => ['policy', ['value' => 'true'] + $field, 'policy default  coverage = "true"'];
        yield 'null' => ['policy', ['value' => null] + $field, 'policy default  coverage = null'];
        yield 'text that reads as null' => ['policy', ['value' => 'null'] + $field, 'policy default  coverage = "null"'];
        yield 'count' => ['policy', ['value' => 0] + $field, 'policy default  coverage = 0'];
        yield 'text that reads as a count' => ['policy', ['value' => '0'] + $field, 'policy default  coverage = "0"'];
        yield 'expansion' => ['expansion', ['field' => 'provisional', 'value' => false] + $field, 'expansion default  provisional = false'];
        $member = ['view' => 'default', 'name' => 'App\A', 'layer' => 'orders', 'edgeEndOnly' => false, 'uncertain' => false];
        yield 'assignment' => ['membership', $member + ['contender' => null], 'assignment default  App\A  orders'];
        yield 'possible owner' => [
            'membership',
            ['layer' => null, 'edgeEndOnly' => true, 'uncertain' => true, 'contender' => 'billing'] + $member,
            'assignment default  App\A  (no layer)  edge end only  uncertain  possible owner billing',
        ];
        yield 'exposed class' => ['exposes', $member, 'exposed default  App\A  orders'];
        yield 'entry criterion' => ['entryCriteria', ['position' => 1, 'field' => 'membership.mode', 'value' => 'any'], 'entry criterion [1]  membership.mode = any'];
        yield 'entry outcome' => ['entryOutcomes', ['name' => 'App\A', 'outcomes' => '1?0'], 'entry outcome App\A  1?0'];
        yield 'reach limit' => ['maxReachWork', ['value' => 500], 'max reach work 500'];
    }

    #[Test]
    public function itSaysWhyAComparisonCannotBeTrustedEvenWithoutChanges(): void
    {
        $answer = self::comparison([]);
        self::assertSame(['Before: one  5s ago  analyzed files 3', 'After: two  5s ago  analyzed files 3', 'No changes in recorded facts.'], self::lines(DiffText::answer($answer)));
        $answer['scopeChanged'] = $answer['configurationChanged'] = true;
        $answer['after'] = ['complete' => false, 'generatedExcludedFiles' => 1, 'excluded' => 2, 'failures' => 4, 'clockRegression' => true] + $answer['after'];
        self::assertSame([
            'Before: one  5s ago  analyzed files 3',
            'After: two  clock regression  analyzed files 3  generated files skipped 1  excluded paths 2  failures 4  incomplete',
            'Configuration changed: recorded values or the places that write them differ, so the scope may differ too.',
            'No changes in recorded facts.',
        ], self::lines(DiffText::answer($answer)));
        $answer['configurationChanged'] = false;
        self::assertSame('Scope changed: the analysed paths, exclusions or suppressions differ.', self::lines(DiffText::answer($answer))[2]);
    }

    #[Test]
    public function itRefusesToDropAComparisonSectionItCannotPrint(): void
    {
        $this->expectException(LogicException::class);
        self::lines(DiffText::answer(self::comparison(['added later' => ['added' => [], 'removed' => [], 'omitted' => ['added' => 0, 'removed' => 0]]])));
    }

    /**
     * @param array<string,mixed> $sections
     *
     * @return array<string,mixed>
     */
    private static function comparison(array $sections): array
    {
        $side = [
            'created' => 0, 'scope' => 's', 'configuration' => 'c', 'complete' => true, 'analyzedFiles' => 3,
            'generatedExcludedFiles' => 0, 'excluded' => 0, 'failures' => 0, 'ageSeconds' => 5, 'clockRegression' => false,
        ];

        return ['before' => ['id' => 'one'] + $side, 'after' => ['id' => 'two'] + $side, 'scopeChanged' => false, 'configurationChanged' => false] + $sections;
    }

    /**
     * @param array<string,mixed> $change
     *
     * @return array<string,mixed>
     */
    private static function assignment(array $change): array
    {
        return $change + [
            'fqn' => 'A', 'view' => 'roles', 'edgeEndOnly' => false, 'hasLayers' => true, 'provisional' => false,
            'assigned' => null, 'firstEstablished' => null, 'contendingMatches' => self::NONE, 'shadowed' => self::NONE, 'shadowedBy' => null,
            'undecided' => self::NONE, 'contenders' => self::NONE, 'chainStopsAt' => self::NONE, 'unansweredExcludes' => self::NONE, 'excluded' => self::NONE,
        ];
    }

    /** @return array{from:string,to:string,file:string,line:int,kind:string} */
    private static function link(string $from, string $to, int $line, string $kind = 'new', string $file = 'a.php'): array
    {
        return ['from' => $from, 'to' => $to, 'file' => $file, 'line' => $line, 'kind' => $kind];
    }

    /**
     * @param iterable<string> $lines
     *
     * @return list<string>
     */
    private static function lines(iterable $lines): array
    {
        return iterator_to_array($lines, false);
    }
}
