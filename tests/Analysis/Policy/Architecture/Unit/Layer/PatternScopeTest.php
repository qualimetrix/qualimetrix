<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Layer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\Layer\PatternScope;

#[CoversClass(PatternScope::class)]
final class PatternScopeTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function provideContainmentCases(): iterable
    {
        yield 'catch-all contains a subtree' => ['**', 'App\\Service\\**', true];
        yield 'catch-all does not contain itself' => ['**', '**', false];
        yield 'subtree does not contain the catch-all' => ['App\\**', '**', false];
        yield 'parent subtree contains a child subtree' => ['App\\**', 'App\\Http\\**', true];
        yield 'child subtree does not contain its parent' => ['App\\Http\\**', 'App\\**', false];
        yield 'identical patterns are not strict' => ['App\\Http\\**', 'App\\Http\\**', false];
        yield 'inclusive prefix contains its own strict subtree' => ['App\\Http', 'App\\Http\\**', true];
        yield 'strict subtree does not contain its inclusive prefix' => ['App\\Http\\**', 'App\\Http', false];
        yield 'segment boundary is respected' => ['App\\Http', 'App\\HttpKernel\\**', false];
        yield 'siblings are unrelated' => ['App\\Http\\**', 'App\\Cli\\**', false];
    }

    #[Test]
    #[DataProvider('provideContainmentCases')]
    public function itDecidesStrictContainmentOfNamespaceSubtrees(string $outer, string $inner, bool $expected): void
    {
        $outerScope = PatternScope::fromCriterion(self::pattern($outer));
        $innerScope = PatternScope::fromCriterion(self::pattern($inner));

        self::assertNotNull($outerScope);
        self::assertNotNull($innerScope);
        self::assertSame($expected, $outerScope->strictlyContains($innerScope));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function provideWildcardContainment(): iterable
    {
        yield 'inclusive subtree contains the exact name' => ['App\Invoice', 'class(App\Invoice)', true];
        yield 'strict subtree omits the exact name' => ['App\Invoice\**', 'class(App\Invoice)', false];
        yield 'exact child' => ['App\**', 'class(App\Invoice)', true];
        yield 'exact peer' => ['App\Invoice', 'class(App\Invoice2)', false];
        yield 'segment glob below the subtree' => ['App\\Billing\\**', 'App\\Billing\\Api\\*Tariff*\\**', true];
        yield 'glob right under the subtree prefix' => ['App\\Billing\\**', 'App\\Billing\\*\\Door', true];
        yield 'single-character glob' => ['App\\**', 'App\\Ser?ice\\**', true];
        yield 'leading glob under the catch-all' => ['**', '**\\*Service', true];
        yield 'glob above the subtree' => ['App\\Billing\\**', 'App\\*\\Api\\**', false];
        yield 'glob beside the subtree' => ['App\\Billing\\**', 'App\\BillingLegacy\\*\\Door', false];
        yield 'repeated any-depth glob leaves nothing out' => ['App\\**', 'App\\**\\**', false];
        yield 'any-depth glob over any segment covers the same subtree' => ['App\\**', 'App\\**\\*', false];
        yield 'any segment at any depth equals the catch-all' => ['**', '**\\*', false];
        yield 'any non-empty segment at any depth covers the same subtree' => ['App\\**', 'App\\**\\?*', false];
        yield 'one fixed level is narrower than the subtree' => ['App\\**', 'App\\*', true];
        yield 'plain subtrees keep their comparison' => ['App\\**', 'App\\Http\\**', true];
    }

    #[Test]
    #[DataProvider('provideWildcardContainment')]
    public function itComparesAWildcardPatternWithAWiderSubtree(string $outer, string $inner, bool $expected): void
    {
        self::assertSame($expected, PatternScope::fromCriterion(self::pattern($outer))?->strictlyContainsPattern(self::pattern($inner)));
    }

    #[Test]
    public function itNeverContainsANonPatternCriterion(): void
    {
        self::assertFalse(PatternScope::fromCriterion(self::pattern('App\\**'))?->strictlyContainsPattern(new MatchedCriterion(MatchedCriterionKind::Suffix, 'Repository')));
    }

    /**
     * @return iterable<string, array{0: MatchedCriterion}>
     */
    public static function provideUndecidableCriteria(): iterable
    {
        yield 'an exact name is not a subtree' => [self::pattern('class(App\Invoice)')];
        yield 'mid-pattern wildcard' => [self::pattern('App\\**\\Foo')];
        yield 'partial segment wildcard' => [self::pattern('**\\*Service')];
        yield 'character class' => [self::pattern('App\\[AB]pi\\**')];
        yield 'single-character wildcard' => [self::pattern('App\\Ser?ice\\**')];
        yield 'single-segment star' => [self::pattern('App\\*')];
        yield 'trailing backslash' => [self::pattern('App\\')];
        yield 'unexpanded capture' => [self::pattern('App\\{module}\\**')];
        yield 'suffix criterion' => [new MatchedCriterion(MatchedCriterionKind::Suffix, 'Repository')];
        yield 'implements criterion' => [new MatchedCriterion(MatchedCriterionKind::Implements, 'App\\Marker')];
        yield 'extends criterion' => [new MatchedCriterion(MatchedCriterionKind::Extends, 'App\\Base')];
        yield 'attribute criterion' => [new MatchedCriterion(MatchedCriterionKind::Attribute, 'App\\Tag')];
        yield 'backslash-only pattern' => [self::pattern('\\')];
    }

    /**
     * A criterion whose covered set is not a namespace subtree must be
     * undecidable, so the caller keeps its diagnostic instead of guessing.
     */
    #[Test]
    #[DataProvider('provideUndecidableCriteria')]
    public function itRefusesToScopeCriteriaThatAreNotNamespaceSubtrees(MatchedCriterion $criterion): void
    {
        self::assertNull(PatternScope::fromCriterion($criterion));
    }

    private static function pattern(string $value): MatchedCriterion
    {
        return new MatchedCriterion(MatchedCriterionKind::Pattern, $value);
    }
}
