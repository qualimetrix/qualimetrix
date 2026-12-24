<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\ConfigSchema;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricReachInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReachCatalogInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitPolicy;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitPolicySection;
use Qualimetrix\Infrastructure\Rule\ChannelUniverse;
use Qualimetrix\Tests\Analysis\Configuration\Support\LayeredDocument;

#[CoversClass(ExitPolicy::class)]
#[CoversClass(ExitPolicySection::class)]
final class ExitPolicyTest extends TestCase
{
    /**
     * A `fail_on: info` inherited from an older config must be named as no
     * longer supported rather than silently read as "fail on everything".
     */
    #[Test]
    public function itRejectsInfoAsAFailOnThreshold(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('report-only');

        ExitPolicy::fromResolvedValue(self::document('info')->resolved()->get(ConfigSchema::FAIL_ON), self::channels());
    }

    #[Test]
    public function itRefusesToBeConstructedWithInfoAtAll(): void
    {
        $this->expectException(ConfigurationRefusal::class);

        new ExitPolicy(Severity::Info);
    }

    #[Test]
    #[DataProvider('provideAcceptedValues')]
    public function itAcceptsTheRemainingThresholds(mixed $configured, Severity|false|null $expected): void
    {
        self::assertSame($expected, ExitPolicy::fromResolvedValue(self::document($configured)->resolved()->get(ConfigSchema::FAIL_ON), self::channels())->failOn);
    }

    /** @return iterable<string, array{mixed, Severity|false|null}> */
    public static function provideAcceptedValues(): iterable
    {
        yield 'none' => ['none', false];
        yield 'warning' => ['warning', Severity::Warning];
        yield 'error' => ['error', Severity::Error];
        yield 'unset' => [null, null];
    }

    #[Test]
    #[DataProvider('provideValuesTheEngineRefuses')]
    public function itTrustsTheEngineToHaveRefusedEveryOtherValue(mixed $configured): void
    {
        $entry = self::createStub(ResolvedValueInterface::class);
        $entry->method('plain')->willReturn($configured);
        $value = self::createStub(ResolvedMapInterface::class);
        $value->method('entries')->willReturn([ExitPolicy::DEFAULT_ENTRY => $entry]);

        $this->expectException(LogicException::class);

        ExitPolicy::fromResolvedValue($value, self::channels());
    }

    /** @return iterable<string, array{mixed}> */
    public static function provideValuesTheEngineRefuses(): iterable
    {
        yield 'a severity instance' => [Severity::Warning];
        yield 'info' => ['info'];
        yield 'an unknown word' => ['warnin'];
        yield 'false' => [false];
    }

    #[Test]
    public function itNamesTheAllowedValuesAtAClosedPosition(): void
    {
        try {
            self::document('warnin');
            self::fail('An unknown threshold was accepted.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('must be one of none, warning, error, got "warnin".', $refusal->summary());
            $position = $refusal->position();
            self::assertNotNull($position);
            self::assertSame('warnin', $position->written);
            self::assertSame(ExitPolicy::acceptedWords(), $position->accepted);
            self::assertTrue($position->closed);
        }
    }

    #[Test]
    #[TestWith(['warnin'])]
    #[TestWith(['Info'])]
    #[TestWith([true])]
    public function itExplainsUnknownThresholdsWithoutInfoAdvice(string|bool $configured): void
    {
        try {
            self::document($configured);
            self::fail('An unknown threshold was accepted.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringNotContainsString('report-only', $refusal->summary());
            self::assertStringEndsWith('Use "none" to never fail on findings.', $refusal->summary());
        }
    }

    #[Test]
    public function itRefusesAuthoredFalseAndNamesItsFile(): void
    {
        try {
            self::document(false);
            self::fail('The retired boolean spelling of fail_on was accepted.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertSame('qmx.yaml', $refusal->sources()[0]->locator());
            self::assertSame(['fail_on'], $refusal->position()?->segments);
            self::assertStringContainsString('must be string (one of none, warning, error), got bool', $refusal->summary());
            self::assertStringContainsString('use "none"', $refusal->summary());
        }
    }

    #[Test]
    public function itKeepsTheProgrammaticNeverFailValue(): void
    {
        self::assertFalse((new ExitPolicy(false))->failOn);
    }

    #[Test]
    public function itUsesTheWinningThreshold(): void
    {
        $document = LayeredDocument::of([
            ['source' => 'lower.yaml', 'values' => [ConfigSchema::FAIL_ON => 'warning']],
            ['source' => 'cli', 'values' => [ConfigSchema::FAIL_ON => 'error']],
        ], AbsolutePath::fromString('/project'));

        self::assertSame(Severity::Error, ExitPolicy::fromResolvedValue($document->resolved()->get(ConfigSchema::FAIL_ON), self::channels())->failOn);
    }

    #[Test]
    #[TestWith(['warnin'])]
    #[TestWith(['info'])]
    public function itRefusesAnInvalidThresholdEvenWhenTheCommandLineOverridesIt(string $threshold): void
    {
        try {
            LayeredDocument::of([
                ['source' => 'qmx.yaml', 'values' => [ConfigSchema::FAIL_ON => $threshold]],
                ['source' => 'cli', 'values' => [ConfigSchema::FAIL_ON => 'error']],
            ], AbsolutePath::fromString('/project'));
            self::fail('The command line hid an invalid fail_on threshold.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertSame('qmx.yaml', $refusal->sources()[0]->locator());
            self::assertSame(['fail_on'], $refusal->position()?->segments);
            self::assertStringContainsString('must be one of none, warning, error', $refusal->summary());
        }
    }

    /** @param array<string, string> $policy */
    #[Test]
    #[DataProvider('provideSelectivePolicies')]
    public function itLetsTheMostExactSelectorDecide(array $policy, string $producer, string $channel, SymbolPath $symbol, Severity $severity, bool $fails): void
    {
        $finding = self::finding($producer, $channel, $symbol, $severity);

        self::assertSame($fails ? [$finding] : [], self::policy([$policy])->failing([$finding]));
    }

    /** @return iterable<string, array{array<string, string>, string, string, SymbolPath, Severity, bool}> */
    public static function provideSelectivePolicies(): iterable
    {
        $class = SymbolPath::forClass('App', 'Order');
        $project = SymbolPath::forProject();
        $type = ['design.type-coverage', 'design.type-coverage.param', $class];
        $ccn = ['complexity.ccn', 'complexity.ccn', $class];

        yield 'an unnamed warning keeps the built-in default' => [['design.*' => 'warning'], ...$ccn, Severity::Warning, false];
        yield 'an unnamed error keeps the built-in default' => [['design.*' => 'none'], ...$ccn, Severity::Error, true];
        yield 'default answers for the rest' => [['default' => 'warning', 'design.*' => 'none'], ...$ccn, Severity::Warning, true];
        yield 'a group' => [['complexity.*' => 'warning'], ...$ccn, Severity::Warning, true];
        yield 'a group switched off, error included' => [['complexity.*' => 'none'], ...$ccn, Severity::Error, false];
        yield 'info never fails' => [['default' => 'warning', 'complexity.*' => 'warning'], ...$ccn, Severity::Info, false];
        yield 'a group at one level beats the group' => [['complexity.*' => 'none', 'complexity.*:class' => 'warning'], ...$ccn, Severity::Warning, true];
        yield 'a group at another level does not address' => [['complexity.*:callable' => 'warning'], ...$ccn, Severity::Warning, false];
        yield 'a longer group beats a shorter one' => [['design.type-coverage.*' => 'warning', 'design.*' => 'none'], ...$type, Severity::Warning, true];
        yield 'a longer group beats a shorter one, whatever the order' => [['design.*' => 'none', 'design.type-coverage.*' => 'warning'], ...$type, Severity::Warning, true];
        yield 'a producer beats its groups' => [['design.type-coverage' => 'warning', 'design.type-coverage.*' => 'none'], ...$type, Severity::Warning, true];
        yield 'a channel beats its producer' => [['design.type-coverage.param' => 'none', 'design.type-coverage' => 'warning'], ...$type, Severity::Warning, false];
        yield 'a channel at one level beats the channel' => [['complexity.ccn' => 'warning', 'complexity.ccn:class' => 'none'], ...$ccn, Severity::Warning, false];
        yield 'an unused baseline entry' => [['baseline.unused-entry' => 'warning'], 'baseline.unused-entry', 'baseline.unused-entry', $project, Severity::Warning, true];
    }

    /**
     * @param list<string|array<string, string>> $layers lowest precedence first
     * @param list<string> $expected channels of the warnings that fail
     */
    #[Test]
    #[DataProvider('provideLayers')]
    public function itComposesThePolicyFromItsLayers(array $layers, array $expected): void
    {
        $class = SymbolPath::forClass('App', 'Order');
        $findings = [
            self::finding('complexity.ccn', 'complexity.ccn', $class, Severity::Warning),
            self::finding('design.type-coverage', 'design.type-coverage.param', $class, Severity::Warning),
        ];

        self::assertSame($expected, array_map(static fn(Finding $finding): string => $finding->code, self::policy($layers)->failing($findings)));
    }

    /** @return iterable<string, array{list<string|array<string, string>>, list<string>}> */
    public static function provideLayers(): iterable
    {
        yield 'a word below stays the default of a map' => [['warning', ['design.*' => 'none']], ['complexity.ccn']];
        yield 'a word above replaces a map' => [[['complexity.ccn' => 'warning'], 'error'], []];
        yield 'a word above replaces a map that switched channels off' => [[['complexity.ccn' => 'none'], 'warning'], ['complexity.ccn', 'design.type-coverage.param']];
        yield 'an exact entry below survives a default above' => [[['complexity.ccn' => 'warning'], ['default' => 'error', 'design.*' => 'warning']], ['complexity.ccn', 'design.type-coverage.param']];
        yield 'an exact entry below beats a group above' => [[['complexity.ccn' => 'warning'], ['complexity.*' => 'none']], ['complexity.ccn']];
        yield 'the same entry above wins' => [[['complexity.ccn' => 'warning'], ['complexity.ccn' => 'none']], []];
    }

    #[Test]
    #[TestWith(['complexty.*', 'does not match any registered producer or channel'])]
    #[TestWith(['complexity', 'Write "complexity.*" to select its descendants.'])]
    #[TestWith(['complexity.ccn:namespace', 'complexity.ccn'])]
    #[TestWith(['architecture.empty-template', 'addresses only configuration errors'])]
    #[TestWith(['*', 'Rule selector "*"'])]
    public function itRefusesASelectorThatCannotDecideAnything(string $selector, string $expected): void
    {
        foreach (['warning', null] as $word) {
            try {
                self::policy([[$selector => $word]]);
                self::fail('A selector that decides nothing was accepted.');
            } catch (ConfigurationRefusal $refusal) {
                self::assertStringContainsString($expected, $refusal->summary());
                self::assertSame('layer-0.yaml', $refusal->sources()[0]->locator());
            }
        }
    }

    #[Test]
    #[TestWith(['info', 'report-only'])]
    #[TestWith([false, 'use "none"'])]
    #[TestWith(['warnin', 'must be one of none, warning, error'])]
    public function itRefusesAnEntryValueAsItRefusesTheWord(string|bool $value, string $expected): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage($expected);

        self::document(['complexity.ccn' => $value]);
    }

    /** @param list<string|array<string, ?string>> $layers lowest precedence first */
    private static function policy(array $layers): ExitPolicy
    {
        $sources = [];
        foreach ($layers as $index => $value) {
            $sources[] = ['source' => \sprintf('layer-%d.yaml', $index), 'values' => [ConfigSchema::FAIL_ON => $value]];
        }

        return ExitPolicy::fromResolvedValue(
            LayeredDocument::of($sources, AbsolutePath::fromString('/project'))->resolved()->get(ConfigSchema::FAIL_ON),
            self::channels(),
        );
    }

    private static function finding(string $producer, string $channel, SymbolPath $symbol, Severity $severity): Finding
    {
        return new Finding(
            location: Location::none(),
            subject: $symbol->getType() === SymbolType::Project
                ? MetricSubject::aggregate($symbol)
                : MetricSubject::declaration(DeclarationPath::of($symbol, RelativePath::fromString('src/Order.php'), DeclarationOrdinal::fromRank(0))),
            symbolPath: $symbol,
            ruleName: $producer,
            code: $channel,
            message: 'message',
            severity: $severity,
        );
    }

    private static function channels(): ChannelUniverseInterface
    {
        return new ChannelUniverse(
            [
                'complexity.ccn' => ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Callable, SymbolLevel::Class_),
                'design.type-coverage.param' => ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Class_),
                'baseline.unused-entry' => ChannelDeclaration::occurrence(SymbolLevel::Project),
                'architecture.empty-template' => ChannelDeclaration::occurrence(SymbolLevel::Project)->asConfigurationError(),
            ],
            [
                'complexity.ccn' => ['complexity.ccn'],
                'design.type-coverage' => ['design.type-coverage.param'],
                'baseline.unused-entry' => ['baseline.unused-entry'],
                'architecture.layer-declaration' => ['architecture.empty-template'],
            ],
            ['complexity.ccn' => true, 'design.type-coverage' => false, 'baseline.unused-entry' => false, 'architecture.layer-declaration' => false],
            new ResolvedComputedMetricDefinitions([]),
            self::createStub(MetricReachCatalogInterface::class),
            self::createStub(ComputedMetricReachInterface::class),
        );
    }

    private static function document(mixed $value): ConfigurationDocument
    {
        return LayeredDocument::of([
            ['source' => 'qmx.yaml', 'values' => [ConfigSchema::FAIL_ON => $value]],
        ], AbsolutePath::fromString('/project'));
    }
}
