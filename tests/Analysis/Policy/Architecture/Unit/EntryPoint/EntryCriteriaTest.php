<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\EntryPoint;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\EntryCriteria;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(EntryCriteria::class)]
final class EntryCriteriaTest extends TestCase
{
    #[Test]
    public function itMatchesAndExcludesOneEntryNameIndependentlyOfItsDescendants(): void
    {
        $clauses = [
            new MembershipSpec(patterns: ['class(App\Handler)']),
            new MembershipSpec(patterns: ['App'], exclude: new ExcludeSpec(patterns: ['class(App\Handler)'])),
        ];
        self::assertSame('10', LayerCriteriaMatcher::entryOutcomes(new ClassContext('App\Handler', 'Handler'), $clauses));
        self::assertSame('01', LayerCriteriaMatcher::entryOutcomes(new ClassContext('App\Handler\Child', 'Child'), $clauses));
    }

    #[Test]
    public function itCombinesEveryPositiveAndExclusionStateInClauseOrder(): void
    {
        $context = new ClassContext('App\Handler', 'Handler', ancestryCuts: ['parentChain' => ['Vendor\Base'], 'interfaces' => []]);
        $clauses = [];
        foreach ([['suffix' => ['Handler']], ['suffix' => ['Other']], ['implements' => ['App\Port']]] as $positive) {
            foreach ([null, new ExcludeSpec(suffix: ['Handler']), new ExcludeSpec(suffix: ['Other']), new ExcludeSpec(extends: ['App\Base'])] as $exclude) {
                $clauses[] = new MembershipSpec(...$positive, exclude: $exclude);
            }
        }

        self::assertSame('101?0000?0??', LayerCriteriaMatcher::entryOutcomes($context, $clauses));
    }

    #[Test]
    public function itUsesEachSidesOwnModeAndSeparatesMemberAttributes(): void
    {
        $context = new ClassContext('C', 'C', memberAttributeFqns: ['App\Route'], implicitStringableKnown: false);
        $unknown = ['Stringable'];
        $route = ['App\Route'];
        self::assertSame('1?01?', LayerCriteriaMatcher::entryOutcomes($context, [
            new MembershipSpec(implements: $unknown, memberAttributes: $route),
            new MembershipSpec(implements: $unknown, memberAttributes: $route, mode: MatchMode::All),
            new MembershipSpec(implements: $unknown, attributes: $route, mode: MatchMode::All),
            new MembershipSpec(suffix: ['C'], exclude: new ExcludeSpec(attributes: $route, implements: $unknown, mode: MatchMode::All)),
            new MembershipSpec(suffix: ['C'], exclude: new ExcludeSpec(attributes: $route, implements: $unknown)),
        ]));
    }

    #[Test]
    public function itReservesOnlyDistinctDeclaredNamesAndRetainsDuplicateAlternatives(): void
    {
        $a = SymbolPath::fromClassFqn('App\A');
        $classes = new ClassSet([SymbolPath::fromClassFqn('Z'), $a, $a], new ClassContextFactory());
        $clauses = [
            new MembershipSpec(suffix: ['A', 'A'], exclude: new ExcludeSpec(patterns: [str_repeat('P', 32), str_repeat('P', 33)])),
            new MembershipSpec(suffix: ['Z']),
        ];
        foreach ([16, 17] as $limit) {
            $work = new ReachWork($limit);
            self::assertSame([], EntryCriteria::live($classes, [], $work));
            self::assertSame(['App\A' => '10', 'Z' => '01'], EntryCriteria::live($classes, $clauses, $work));
        }
        $this->expectException(ReachLimit::class);
        EntryCriteria::live($classes, $clauses, new ReachWork(15));
    }

    #[Test]
    public function itRefusesBothAncestryPassesAndAllAlternativesBeforeReadingAnUnboundContext(): void
    {
        $classes = new ClassSet([SymbolPath::fromClassFqn('A')], new ClassContextFactory());
        $clause = new MembershipSpec(
            attributes: ['App\Command'],
            implements: array_fill(0, 100, 'App\Port'),
            exclude: new ExcludeSpec(extends: ['App\Base'], memberAttributes: ['App\Route']),
        );
        $this->expectException(ReachLimit::class);
        EntryCriteria::live($classes, [$clause], new ReachWork(204));
    }
}
