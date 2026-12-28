<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Layer;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\CapturePatternCompiler;
use ReflectionMethod;

#[CoversClass(CapturePattern::class)]
#[CoversClass(CapturePatternCompiler::class)]
final class CapturePatternTest extends TestCase
{
    #[Test]
    public function itMatchesLongAndCollidingExactNamesWithoutUsingTheRegexCache(): void
    {
        $names = ['App\N69', 'App\N202', str_repeat('A', 394)];
        self::assertSame(crc32('class(App\N69)') & 1023, crc32('class(App\N202)') & 1023);
        foreach ($names as $candidate) {
            foreach ($names as $name) {
                $pattern = 'class(' . $name . ')';
                self::assertFalse(CapturePattern::needsRegex($pattern));
                self::assertSame($name === $candidate, CapturePattern::matches($pattern, $candidate));
            }
        }
    }

    #[Test]
    public function itMatchesOnlyTheWrittenClassNameOnBothPaths(): void
    {
        foreach (['Invoice', 'App\Billing\Invoice', '_Name2\Étage', "\x80\\A\xff"] as $name) {
            $source = 'class(' . $name . ')';
            $pattern = CapturePattern::compile($source);
            self::assertSame($source, $pattern->rawPattern);
            self::assertSame($name, $pattern->exactName);
            self::assertSame($name, CapturePatternCompiler::exactNameOf($source));
            self::assertNull($pattern->literalSubtreePrefix());
            self::assertNull($pattern->withLiteralSubtreePrefix('Other'));
            self::assertFalse(CapturePattern::needsRegex($source));
            self::assertSame([], $pattern->variableNames);
            self::assertSame($source, $pattern->substitute(['m' => 'Other']));
            foreach ([$name, strtolower($name), $name . '\Internal', $name . '2', $name . "\n", $source, ''] as $candidate) {
                $expected = $candidate === $name;
                self::assertSame($expected, CapturePattern::matches($source, $candidate));
                self::assertSame($expected ? [] : null, $pattern->match($candidate));
                self::assertSame((int) $expected, preg_match($pattern->regex, $candidate));
            }
        }
    }

    #[Test]
    public function itKeepsOrdinaryPatternsDistinctFromExactNames(): void
    {
        foreach (['class', 'className', 'App\Invoice', 'App\Invoice\**', 'App\*', 'App\{m}'] as $source) {
            self::assertNull(CapturePatternCompiler::exactNameOf($source));
            self::assertNull(CapturePattern::compile($source)->exactName);
        }
    }

    #[Test]
    #[DataProvider('invalidExactPatterns')]
    public function itRejectsInvalidExactNamesOnBothPaths(string $source): void
    {
        try {
            CapturePattern::compile($source);
            self::fail('Compilation accepted an invalid exact name.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($source, $error->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        CapturePattern::matches($source, 'App\Invoice');
    }

    /** @return iterable<array{string}> */
    public static function invalidExactPatterns(): iterable
    {
        foreach (['', '\App', 'App\\', 'App\\\\Invoice', '1App', 'App\2nd', 'App\*', 'App\**', 'App\?', 'App\{m}',
            'class(App)', 'App()', 'App|Other', 'App-Name', ' App', 'App ', 'App Name', "App\n", "App\0"] as $name) {
            yield ['class(' . $name . ')'];
        }
        foreach (['Class(App)', 'class (App)', 'class(App', 'class(App)\Child', "class(App)\n"] as $source) {
            yield [$source];
        }
    }

    #[Test]
    public function itReusesBothPatternsThatPreviouslySharedACacheSlot(): void
    {
        $method = new ReflectionMethod(CapturePattern::class, 'matches');
        self::assertSame(crc32('App\Type258?') & 1023, crc32('App\Type306?') & 1023);
        self::assertTrue(CapturePattern::matches('App\Type258?', 'App\Type258s'));
        self::assertFalse(CapturePattern::matches('App\Type306?', 'App\Type258s'));
        self::assertTrue(CapturePattern::matches('App\Type258?', 'App\Type258s'));
        $warm = $method->getStaticVariables()['compiled'];
        self::assertArrayHasKey('App\Type258?', $warm);
        self::assertArrayHasKey('App\Type306?', $warm);
        self::assertTrue(CapturePattern::matches('App\Type306?', 'App\Type306s'));
        self::assertFalse(CapturePattern::matches('App\Type258?', 'App\Type306s'));
        self::assertSame($warm, $method->getStaticVariables()['compiled']);
    }

    #[Test]
    public function itEvictsOnlyAfterSuccessfullyCompilingANewCacheablePattern(): void
    {
        $method = new ReflectionMethod(CapturePattern::class, 'matches');
        for ($i = 0; $i < 1024; ++$i) {
            CapturePattern::matches("Cache\\Entry$i?", '');
        }
        $full = $method->getStaticVariables()['compiled'];
        self::assertCount(1024, $full);
        $oldest = array_key_first($full);
        CapturePattern::matches($oldest, '');
        try {
            CapturePattern::matches('Bad{', '');
            self::fail('Invalid pattern accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame($full, $method->getStaticVariables()['compiled']);
        }
        $boundary = str_repeat('X', 399) . '?';
        CapturePattern::matches($boundary, '');
        $current = $method->getStaticVariables()['compiled'];
        self::assertCount(1024, $current);
        self::assertArrayNotHasKey($oldest, $current);
        self::assertArrayHasKey($boundary, $current);
    }

    #[Test]
    public function itAnswersSubtreePatternsExactlyAsTheirCompiledRegex(): void
    {
        $patterns = ['App', 'App\Order', 'App\**', 'App\Order\**', 'app\order', '~App', 'App\Orders.v1'];
        $names = [
            '', 'App', 'App\\', 'App\Order', 'App\Order\\', 'App\Order\Line', 'App\Order\Line\Item', 'App\Orders',
            'App\Orders\Line', 'app\order', 'Lib\App\Order', "App\\\n", "App\nOrder", "App\Order\\\nLine", "App\Order\\Line\n",
            "App\Order\n", '~App', '~App\Order', 'App\Orders.v1\Line', 'App\OrdersXv1\Line',
        ];
        $hits = 0;
        foreach ($patterns as $pattern) {
            self::assertNotNull(CapturePatternCompiler::subtreePrefixLength($pattern), $pattern);
            $compiled = CapturePattern::compile($pattern);
            foreach ($names as $name) {
                $expected = $compiled->match($name) !== null;
                $hits += (int) $expected;
                self::assertSame($expected, CapturePattern::matches($pattern, $name), $pattern . ' / ' . json_encode($name));
            }
        }
        self::assertGreaterThan(20, $hits);
    }

    #[Test]
    #[DataProvider('provideNonSubtreePatterns')]
    public function itLeavesOtherPatternsToTheCompiler(string $pattern): void
    {
        self::assertNull(CapturePatternCompiler::subtreePrefixLength($pattern));
    }

    /** @return iterable<string, array{string}> */
    public static function provideNonSubtreePatterns(): iterable
    {
        foreach (['', '**', '\**', 'App**', 'App\*', 'App\?*', 'App\{m}', 'App\*\**', 'App\**\Order', '\App', 'App\\', 'App\\\\Order', 'App\\\\**', 'App[a]', 'App$'] as $pattern) {
            yield json_encode($pattern, \JSON_THROW_ON_ERROR) => [$pattern];
        }
    }

    #[Test]
    public function itStillRejectsAMalformedNameOnMatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CapturePattern::matches('App\\\\Order', 'App\Order');
    }

    // -------------------------------------------------------------------------
    // Variable extraction
    // -------------------------------------------------------------------------

    #[Test]
    public function itExtractsNoVariablesFromAPatternWithoutCaptures(): void
    {
        self::assertSame([], CapturePattern::extractVariables('App\\Service\\**'));
    }

    #[Test]
    public function itExtractsEveryCaptureVariableName(): void
    {
        self::assertSame(
            ['tenant', 'module'],
            CapturePattern::extractVariables('App\\{tenant}\\Module\\{module}\\Domain\\**'),
        );
    }

    #[Test]
    public function itExtractsTheVariableNameOfAMultiSegmentCapture(): void
    {
        self::assertSame(
            ['module'],
            CapturePattern::extractVariables('App\\Module\\{module:**}\\Domain'),
        );
    }

    #[Test]
    public function itDistinguishesAPlainGlobFromACapturingPattern(): void
    {
        self::assertFalse(CapturePattern::isCaptureProducing('App\\Service\\**'));
        self::assertTrue(CapturePattern::isCaptureProducing('App\\Module\\{module}\\Service'));
    }

    // -------------------------------------------------------------------------
    // Compile + match
    // -------------------------------------------------------------------------

    #[Test]
    public function itMatchesASingleSegmentCaptureAndExtractsItsBinding(): void
    {
        $pattern = CapturePattern::compile('App\\Module\\{module}\\Domain');

        self::assertSame(['module' => 'Order'], $pattern->match('App\\Module\\Order\\Domain'));
        self::assertSame(['module' => 'Audit'], $pattern->match('App\\Module\\Audit\\Domain'));
    }

    #[Test]
    public function itAcceptsTheExplicitSingleSegmentCaptureSpelling(): void
    {
        $pattern = CapturePattern::compile('App\\Module\\{module:*}\\Domain');

        self::assertSame(['module' => 'Order'], $pattern->match('App\\Module\\Order\\Domain'));
        self::assertNull($pattern->match('App\\Module\\Sales\\Order\\Domain'));
    }

    #[Test]
    public function itTreatsABareFqnAsAnInclusiveBoundaryAwareSubtree(): void
    {
        $pattern = CapturePattern::compile('App\\Service');

        self::assertSame([], $pattern->match('App\\Service'));
        self::assertSame([], $pattern->match('App\\Service\\Order'));
        self::assertNull($pattern->match('App\\ServiceBus'));
    }

    #[Test]
    public function itRefusesASingleSegmentCaptureThatWouldCrossASeparator(): void
    {
        $pattern = CapturePattern::compile('App\\Module\\{module}\\Domain');

        self::assertNull($pattern->match('App\\Module\\Sub\\Order\\Domain'));
    }

    #[Test]
    public function itMatchesAMultiSegmentCaptureAcrossSeparators(): void
    {
        $pattern = CapturePattern::compile('App\\Module\\{module:**}\\Domain');

        self::assertSame(['module' => 'Audit'], $pattern->match('App\\Module\\Audit\\Domain'));
        self::assertSame(
            ['module' => 'Reporting\\Sub'],
            $pattern->match('App\\Module\\Reporting\\Sub\\Domain'),
        );
    }

    #[Test]
    public function itMatchesADoubleStarGlobAcrossSeparators(): void
    {
        $pattern = CapturePattern::compile('App\\Module\\{module}\\Domain\\**');

        self::assertSame(
            ['module' => 'Order'],
            $pattern->match('App\\Module\\Order\\Domain\\Entity\\Customer'),
        );
        self::assertSame(
            ['module' => 'Order'],
            $pattern->match('App\\Module\\Order\\Domain\\Customer'),
        );
    }

    #[Test]
    public function itLetsAMiddleDoubleStarSpanZeroOrMoreNamespaceSegments(): void
    {
        $pattern = CapturePattern::compile('App\\**\\Repository');

        self::assertSame([], $pattern->match('App\\Repository'));
        self::assertSame([], $pattern->match('App\\Sales\\Order\\Repository'));
    }

    #[Test]
    public function itRefusesASingleStarGlobThatWouldCrossASeparator(): void
    {
        $pattern = CapturePattern::compile('App\\Service\\*');

        self::assertSame([], $pattern->match('App\\Service\\Customer'));
        self::assertNull($pattern->match('App\\Service\\Subspace\\Customer'));
    }

    #[Test]
    public function itMatchesAQuestionMarkToExactlyOneNonSeparatorCharacter(): void
    {
        $pattern = CapturePattern::compile('App\\?');

        self::assertSame([], $pattern->match('App\\X'));
        self::assertNull($pattern->match('App\\XY'));
        self::assertNull($pattern->match('App\\\\'));
    }

    #[Test]
    public function itMatchesANonCapturePatternWithAnEmptyBindingArray(): void
    {
        $pattern = CapturePattern::compile('App\\Service\\**');

        self::assertSame([], $pattern->match('App\\Service\\User'));
        self::assertNull($pattern->match('App\\Other\\User'));
        self::assertNull($pattern->match('App\\Service'), 'A trailing \\** denotes strict descendants.');
    }

    #[Test]
    public function itProjectsOnlyPlainAndTrailingSubtreePatternsForSpellingSuggestions(): void
    {
        self::assertSame('App\\Service', CapturePattern::compile('App\\Service')->literalSubtreePrefix());
        self::assertSame('App\\Service', CapturePattern::compile('App\\Service\\**')->literalSubtreePrefix());
        self::assertNull(CapturePattern::compile('App\\*\\Service')->literalSubtreePrefix());
        self::assertNull(CapturePattern::compile('App\\{module}\\Service')->literalSubtreePrefix());
        self::assertNull(CapturePattern::compile('**')->literalSubtreePrefix());
        self::assertNull(CapturePattern::compile('App\\S?rvice')->literalSubtreePrefix());
        self::assertNull(CapturePattern::compile('App\\**\\Service')->literalSubtreePrefix());
        self::assertSame('Other\\Service\\**', CapturePattern::compile('App\\Service\\**')->withLiteralSubtreePrefix('Other\\Service'));
        self::assertNull(CapturePattern::compile('App\\*')->withLiteralSubtreePrefix('Other'));
    }

    #[Test]
    public function itExtractsAllBindingsFromAMultiVariableCapture(): void
    {
        $pattern = CapturePattern::compile('App\\{tenant}\\Module\\{module}\\Domain\\**');

        self::assertSame(
            ['tenant' => 'AcmeCorp', 'module' => 'Order'],
            $pattern->match('App\\AcmeCorp\\Module\\Order\\Domain\\Entity\\Customer'),
        );
    }

    #[Test]
    public function itTreatsEveryBackslashAsALiteralSeparator(): void
    {
        // `App\Module\{m}` — `\` between `App` and `Module` is literal, and
        // `\` between `Module` and `{m}` is also literal (no escape semantics
        // for braces — FQNs cannot contain literal braces anyway).
        $pattern = CapturePattern::compile('App\\Module\\{m}');

        self::assertSame(['m' => 'Foo'], $pattern->match('App\\Module\\Foo'));
    }

    // -------------------------------------------------------------------------
    // Grammar errors
    // -------------------------------------------------------------------------

    #[Test]
    public function itRejectsAnEmptyPattern(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('source pattern must not be empty');

        CapturePattern::compile('');
    }

    #[DataProvider('invalidGrammarProvider')]
    #[Test]
    public function itRejectsPatternsWithInvalidCaptureGrammar(string $pattern, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        CapturePattern::compile($pattern);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function invalidGrammarProvider(): iterable
    {
        yield 'unbalanced open' => ['App\\{var', "unbalanced '{'"];
        yield 'unbalanced close' => ['App}var', "unbalanced '}'"];
        yield 'empty capture' => ['App\\{}', "empty capture '{}'"];
        yield 'invalid name digit start' => ['App\\{1var}', "invalid capture name '1var'"];
        yield 'invalid name with hyphen' => ['App\\{a-b}', "invalid capture name 'a-b'"];
        yield 'unknown quantifier' => ['App\\{var:+}', "unknown capture quantifier ':+'"];
        yield 'nested capture' => ['App\\{outer{inner}}', "nested '{'"];
        yield 'duplicate capture name' => ['App\\{m}\\Module\\{m}', "duplicate capture name 'm'"];
        yield 'adjacent captures no separator' => ['App\\{a}{b}', "adjacent captures '{a}{...}'"];
    }

    // -------------------------------------------------------------------------
    // Substitution
    // -------------------------------------------------------------------------

    #[Test]
    public function itSubstitutesVariablesWhilePreservingGlobs(): void
    {
        $pattern = CapturePattern::compile('App\\{tenant}\\Module\\{module}\\Domain\\**');

        self::assertSame(
            'App\\AcmeCorp\\Module\\Order\\Domain\\**',
            $pattern->substitute(['tenant' => 'AcmeCorp', 'module' => 'Order']),
        );
    }

    #[Test]
    public function itLeavesAnUnknownVariablePlaceholderUnsubstituted(): void
    {
        $pattern = CapturePattern::compile('App\\{tenant}\\{module}');

        self::assertSame(
            'App\\AcmeCorp\\{module}',
            $pattern->substitute(['tenant' => 'AcmeCorp']),
        );
    }

    #[Test]
    public function itAppliesASubstitutionToAMultiSegmentCapture(): void
    {
        self::assertSame(
            'App\\Module\\Foo\\Bar\\Domain',
            CapturePattern::applySubstitution('App\\Module\\{m:**}\\Domain', ['m' => 'Foo\\Bar']),
        );
    }

    #[Test]
    public function itAppliesASubstitutionWhilePreservingGlobs(): void
    {
        self::assertSame(
            'App\\Module\\Foo\\Sub\\**',
            CapturePattern::applySubstitution('App\\Module\\{m}\\Sub\\**', ['m' => 'Foo']),
        );
    }

    #[Test]
    public function itNamesEveryTemplateThatCouldProduceALayerName(): void
    {
        $declared = ['fields', '{bc}-admin', '{bc}-import-admin', '{a}-{b}'];

        self::assertSame(['{bc}-admin', '{a}-{b}'], CapturePattern::templatesFor('Billing-admin', $declared));
        self::assertSame(['{bc}-import-admin'], CapturePattern::templatesFor('Billing-import-admin', $declared));
        self::assertSame([], CapturePattern::templatesFor('fields', $declared));
        self::assertSame([], CapturePattern::templatesFor('_Billing-admin', $declared));
    }
}
