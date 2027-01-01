<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\Channel;

use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\JudgedMetrics;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleNameReader;
use Qualimetrix\Analysis\Finding\SuppressionBinding\UnboundSuppressionOptions;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\InlineDirectivePolicyInterface;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use RuntimeException;

/**
 * Drift guard between the production container's STATIC channel
 * declarations and the tracked fixture at `governance/Channel/Fixtures/declared.txt`.
 *
 * The fixture is the oracle, not this test's own expectations and not the
 * integration suite's coverage: a channel a rule declares but the fixture
 * doesn't list fails, and a fixture line naming a channel no rule declares
 * any more also fails. Both directions are real drift. A suite-only
 * guard would silently narrow to whatever tests happen to exercise.
 *
 * Deliberately scoped to {@see ChannelDeclarationRegistryInterface::staticDeclarations()},
 * never to {@see ChannelDeclarationRegistryInterface::declarationFor()}: with
 * any `computed_metrics:` configured, the declared set would contain
 * channels this file — a fixed line list — could never enumerate. The
 * open `computed.*`/`health.*` family is guarded separately by
 * {@see \Qualimetrix\Tests\Infrastructure\Rule\Unit\ChannelUniverseTest}'s
 * run-time resolution cases.
 */
#[CoversClass(ChannelDeclarationRegistryInterface::class)]
final class ChannelDeclarationFixtureDriftTest extends TestCase
{
    /** Channels assembled after rule execution, which suppression under a rule never sees. */
    private const array RUN_AUDITS = [
        'annotation.unused-directive',
        'baseline.unused-entry',
        'discovery.unmatched-exclude',
        'suppression.unmatched-namespace',
        'suppression.unmatched-path',
        'suppression.unmatched-rule-ledger',
    ];

    #[Test]
    public function itListsEveryStaticallyDeclaredChannelInTheFixture(): void
    {
        $actual = self::realStaticDeclarations();
        $expected = self::readFixture();

        foreach ($actual as $key => $declaration) {
            self::assertArrayHasKey(
                $key,
                $expected,
                \sprintf(
                    'Channel "%s" is statically declared in code but missing from governance/Channel/Fixtures/declared.txt.'
                    . ' Add a line for it — this fixture, not the test suite, is what the drift guard trusts.',
                    $key,
                ),
            );
            // The fixture states the structural facts; a channel's display
            // text is held to its producer by ChannelDescriptionTest instead.
            $expectedFields = get_object_vars(
                $declaration->description === null
                    ? $expected[$key]
                    : $expected[$key]->describedAs($declaration->description),
            );
            $actualFields = get_object_vars($declaration);
            self::assertSame($expected[$key]->isConfigurationError(), $declaration->isConfigurationError(), $key);
            self::assertSame($key === 'architecture.cycle-edge', $declaration->isAggregateSite(), $key);
            self::assertSame(
                \in_array($key, ['architecture.membership-change', 'architecture.new-declaration'], true),
                $declaration->isChangeEvent(),
                $key,
            );
            self::assertSame(
                !$declaration->isConfigurationError() && !\in_array($key, self::RUN_AUDITS, true),
                $declaration->reachedByRuleSuppression,
                $key,
            );
            unset($expectedFields['reachedByRuleSuppression'], $actualFields['reachedByRuleSuppression']);
            // The six structural columns do not encode run-evidence reach or predicates.
            unset($expectedFields['readsRunEvidence'], $actualFields['readsRunEvidence'], $expectedFields['populationGates'], $actualFields['populationGates']);
            self::assertEquals(
                $expectedFields,
                $actualFields,
                \sprintf('Fixture line for "%s" does not match the declaration the code actually registers.', $key),
            );
        }
    }

    #[Test]
    public function itKeepsEveryFixtureLineDeclaredInCode(): void
    {
        $actual = self::realStaticDeclarations();

        foreach (self::readFixture() as $key => $declaration) {
            self::assertArrayHasKey(
                $key,
                $actual,
                \sprintf(
                    'governance/Channel/Fixtures/declared.txt lists "%s", but no rule declares it any more — remove the'
                    . ' stale line (or move it to excluded.txt if the channel now deliberately declares no baseline'
                    . ' support).',
                    $key,
                ),
            );
        }
    }

    /**
     * Structural invariant, independent of {@see ChannelEmissionStaticGuardTest}:
     * a declared channel name is either an emitting name verbatim, or such a
     * name with one `.suffix` appended.
     *
     * An "emitting name" is a real rule's `NAME` constant, a
     * `*_DIAGNOSTIC_NAME` constant {@see LayerDeclarationValidator} emits
     * under, an ordinary diagnostic name in {@see ArchitectureChannels}, an
     * {@see UnboundSuppressionOptions} channel constant, the LCOM
     * method-exclusion diagnostic, or an inline-directive diagnostic name —
     * these producers all emit under names other than their own `NAME`. A
     * declared name that is neither addresses a channel no producer can ever
     * emit, and the drift guard above cannot see it: that one only compares
     * declarations against the fixture, so a typo consistent between the two
     * passes it.
     *
     * This used to be two guards, because a key carried two halves and each
     * needed its own check: the code had to be prefixed by the rule half, and
     * the rule half had to name something real. A channel is one name now, so
     * the two collapse into one — and the failure mode they were split over,
     * "the two halves of one key disagree", stops existing rather than stops
     * being checked.
     */
    #[Test]
    public function itNamesEveryDeclaredChannelAfterAnEmittingNameOrOneSuffixBelowIt(): void
    {
        $knownRuleNames = self::allRuleNames();
        $findings = [];

        foreach (array_keys(self::realStaticDeclarations()) as $key) {
            $lastDot = strrpos($key, '.');
            $parent = $lastDot === false ? null : substr($key, 0, $lastDot);

            if (\in_array($key, $knownRuleNames, true)) {
                continue;
            }

            if ($parent !== null && \in_array($parent, $knownRuleNames, true)) {
                continue;
            }

            $findings[] = $key;
        }

        self::assertSame(
            [],
            $findings,
            \sprintf(
                'Declared channel name(s) that name neither an emitting name (a rule\'s NAME, a'
                . ' Architecture diagnostic constant, an inline-directive diagnostic) nor one'
                . ' ".suffix" below such a name: %s',
                implode(', ', $findings),
            ),
        );
    }

    /**
     * The reclassification itself, pinned as a closed list.
     *
     * The layer, inline directive and namespace limit diagnostics listed below
     * report a configuration mistake rather than code debt. The list is
     * load-bearing in both directions: one more would mean something acquired
     * an unacceptable-as-debt status without the argument for it, and a
     * missing one would mean a diagnostic drifted back to being ratchetable.
     *
     * The negative assertions keep ordinary code debt and cleanup distinct
     * from configuration errors, even within the same producer.
     */
    #[Test]
    public function itDeclaresConfigurationErrorsOnlyForExplicitValidatorChannels(): void
    {
        $configurationErrors = [];

        foreach (self::realStaticDeclarations() as $key => $declaration) {
            if ($declaration->isConfigurationError()) {
                $configurationErrors[] = $key;
            }
        }

        sort($configurationErrors);

        self::assertSame(
            [
                'annotation.invalid-threshold',
                'annotation.unresolved-directive',
                'annotation.unsupported-threshold',
                'architecture.coverage-gap',
                'architecture.direction-use',
                'architecture.empty-template',
                'architecture.pending-layer-matched',
                'architecture.potential-shadow',
                'architecture.required-root',
                'architecture.unreachable-layer',
                'architecture.view-refinement',
                'coupling.unmatched-cbo-limit',
                'coupling.unmatched-ce-limit',
            ],
            $configurationErrors,
        );

        self::assertNotContains(
            'architecture.layer-violation',
            $configurationErrors,
            'architecture.layer-violation reports a forbidden dependency edge — real code debt a project may'
            . ' ratchet down. It is not a configuration error and must stay baselineable.',
        );

        self::assertNotContains(
            'annotation.unused-directive',
            $configurationErrors,
            'annotation.unused-directive reports a suppression that stopped firing — normal debt cleanup, not a'
            . ' mistake. Classifying it as a configuration error would fail every project that fixed a violation'
            . ' and left the annotation behind.',
        );
        foreach (['coupling.cbo', 'coupling.ce', 'coupling.unmatched-framework-namespace'] as $ordinary) {
            self::assertNotContains($ordinary, $configurationErrors);
        }
    }

    /**
     * The other direction of the exclusion fixture.
     *
     * {@see ChannelEmissionStaticGuardTest} checks that an emitted channel is
     * either declared or listed in `excluded.txt`; nothing checked that a
     * line in `excluded.txt` still names a channel the registry does not
     * declare. A stale exclusion is the silent failure mode of that pair: the
     * channel gains a declaration, the guard stops caring about it, and the
     * file goes on asserting a reason that no longer applies.
     */
    #[Test]
    public function itFindsNoExcludedFixtureLineNamingAChannelTheRegistryDeclares(): void
    {
        $declared = self::realStaticDeclarations();
        $stale = [];

        foreach (self::readExcludedFixtureKeys() as $key) {
            if (isset($declared[$key])) {
                $stale[] = $key;
            }
        }

        self::assertSame(
            [],
            $stale,
            \sprintf(
                'excluded.txt claims these channels declare no baseline support, but the registry now declares'
                . ' them — remove the stale exclusion line(s): %s',
                implode(', ', $stale),
            ),
        );
    }

    /**
     * @return list<string>
     */
    private static function readExcludedFixtureKeys(): array
    {
        $path = __DIR__ . '/Fixtures/excluded.txt';
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(\sprintf('Could not read fixture file %s.', $path));
        }

        $keys = [];

        foreach (explode("\n", $contents) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = preg_split('/\s+--\s+/', $line, 2);
            $keys[] = trim($parts === false ? $line : $parts[0]);
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private static function allRuleNames(): array
    {
        $registry = (new ContainerFactory())->create()->get(RuleRegistryInterface::class);
        \assert($registry instanceof RuleRegistryInterface);

        $names = [];
        foreach ($registry->getClasses() as $ruleClass) {
            $names[] = RuleNameReader::read($ruleClass);
        }

        $names[] = LayerDeclarationValidator::COVERAGE_DIAGNOSTIC_NAME;
        $names[] = LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME;
        $names[] = LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME;
        $names[] = LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME;
        $names[] = LayerDeclarationValidator::PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME;
        $names[] = ArchitectureChannels::VIEW_REFINEMENT;
        $names[] = ArchitectureChannels::REQUIRED_ROOT;
        $names[] = ArchitectureChannels::STALE_ROOT_EXCEPTION;
        $names[] = ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME;
        $names[] = ArchitectureChannels::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME;
        $names[] = ArchitectureChannels::LAYER_OVERLAP_DIAGNOSTIC_NAME;
        $names[] = ArchitectureChannels::UNMATCHED_TYPE_DIAGNOSTIC_NAME;

        $names[] = UnboundSuppressionOptions::UNMATCHED_PATH;
        $names[] = UnboundSuppressionOptions::UNMATCHED_NAMESPACE;
        $names[] = UnboundSuppressionOptions::UNMATCHED_RULE_LEDGER;

        $names[] = 'cohesion.unmatched-exclude-method';
        $names[] = 'coupling.unmatched-cbo-limit';
        $names[] = 'coupling.unmatched-ce-limit';
        $names[] = \Qualimetrix\Analysis\Evidence\CircularDependency\Edge\SiteFinding::CHANNEL;

        $names[] = InlineDirectivePolicyInterface::UNRESOLVED_DIRECTIVE_NAME;
        $names[] = InlineDirectivePolicyInterface::UNSUPPORTED_THRESHOLD_NAME;
        $names[] = InlineDirectivePolicyInterface::INVALID_THRESHOLD_NAME;
        $names[] = InlineDirectivePolicyInterface::UNUSED_DIRECTIVE_NAME;

        return $names;
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    private static function realStaticDeclarations(): array
    {
        $registry = (new ContainerFactory())->create()->get(ChannelDeclarationRegistryInterface::class);
        \assert($registry instanceof ChannelDeclarationRegistryInterface);

        return $registry->staticDeclarations();
    }

    /**
     * @return array<string, ChannelDeclaration>
     */
    private static function readFixture(): array
    {
        $path = __DIR__ . '/Fixtures/declared.txt';
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(\sprintf('Could not read fixture file %s.', $path));
        }

        $declarations = [];

        foreach (explode("\n", $contents) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = preg_split('/\s+/', $line);
            self::assertNotFalse($parts, \sprintf('Malformed fixture line: "%s".', $line));
            self::assertContains(\count($parts), [3, 4, 5, 6, 7], \sprintf('Malformed fixture line: "%s".', $line));

            $channelKey = $parts[0];
            $directionSpec = $parts[1];
            $optional = \array_slice($parts, 3);
            $judgedSpec = null;
            $acceptabilitySpec = null;
            $noWarningBoundary = false;
            $followsAddressedRule = false;
            $filterExempt = false;

            foreach ($optional as $token) {
                if ($token === 'no-warning-boundary') {
                    self::assertFalse($noWarningBoundary, 'Duplicate no-warning-boundary token for ' . $channelKey);
                    $noWarningBoundary = true;
                    continue;
                }
                if ($token === 'filter-exempt') {
                    self::assertFalse($filterExempt, 'Duplicate filter-exempt token for ' . $channelKey);
                    $filterExempt = true;
                    continue;
                }
                if ($token === 'follows-addressed-rule') {
                    self::assertFalse($followsAddressedRule, 'Duplicate follows-addressed-rule token for ' . $channelKey);
                    $followsAddressedRule = true;
                    continue;
                }
                if (str_starts_with($token, 'judges:')) {
                    $judgedSpec = $token;

                    continue;
                }

                $acceptabilitySpec = $token;
            }

            $declaration = self::parseDirectionSpec(
                $directionSpec,
                $channelKey,
                self::parseAcceptabilitySpec($acceptabilitySpec, $channelKey),
                self::parseLevelsSpec($parts[2], $channelKey),
                self::parseJudgedSpec($judgedSpec, $channelKey),
            );
            if ($noWarningBoundary) {
                $declaration = $declaration->withoutConfiguredWarningBoundary();
            }
            if ($followsAddressedRule) {
                $declaration = $declaration->selectedAs(\Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::FollowsAddressedRule);
            }
            if ($filterExempt) {
                $declaration = $declaration->selectedAs(\Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::FilterExempt);
            }
            $declarations[$channelKey] = $declaration;
        }

        return $declarations;
    }

    /**
     * Shape belongs to the producer, not to the channel, so this file
     * — and this parser — knows only direction now. `-` means the channel
     * carries none (its producer's declared {@see ChannelShape} is
     * `occurrence`); `higher`/`lower` builds a `magnitude` declaration the
     * same way the old `magnitude:<direction>` spec did.
     *
     * @param non-empty-list<SymbolLevel> $levels
     */
    private static function parseDirectionSpec(
        string $directionSpec,
        string $channelKey,
        bool $configurationError,
        array $levels,
        ?JudgedMetrics $judges,
    ): ChannelDeclaration {
        $declaration = self::parseDirectionOnly($directionSpec, $channelKey, $levels, $judges);

        return $configurationError ? $declaration->asConfigurationError() : $declaration;
    }

    /**
     * The optional `judges:<key>[,<key>…]` token: the catalog
     * metrics the channel's magnitude may be read from, in the order the
     * producer considers them.
     *
     * Absent means the channel declares none, which is the ordinary case for
     * an occurrence channel and the deliberate one for the four magnitudes
     * that publish a number of their own making.
     */
    private static function parseJudgedSpec(?string $spec, string $channelKey): ?JudgedMetrics
    {
        if ($spec === null) {
            return null;
        }

        $keys = array_values(array_filter(
            explode(',', substr($spec, \strlen('judges:'))),
            static fn(string $key): bool => $key !== '',
        ));

        if ($keys === []) {
            throw new RuntimeException(\sprintf(
                'Empty judges: token for channel "%s" in the fixture — omit the token instead.',
                $channelKey,
            ));
        }

        $metrics = JudgedMetrics::of(...$keys);

        return match ($channelKey) {
            'coupling.ce', 'coupling.cbo', 'coupling.distance' => $metrics->explainingNamespace($channelKey . '-own'),
            default => $metrics,
        };
    }

    /**
     * @param non-empty-list<SymbolLevel> $levels
     */
    private static function parseDirectionOnly(
        string $directionSpec,
        string $channelKey,
        array $levels,
        ?JudgedMetrics $judges,
    ): ChannelDeclaration {
        if ($judges !== null) {
            return match ($directionSpec) {
                'higher' => ChannelDeclaration::judging(WorseDirection::Higher, $judges, ...$levels),
                'lower' => ChannelDeclaration::judging(WorseDirection::Lower, $judges, ...$levels),
                default => throw new RuntimeException(\sprintf(
                    'Channel "%s" names judged metrics with direction "%s"; only a magnitude channel judges one.',
                    $channelKey,
                    $directionSpec,
                )),
            };
        }

        return match ($directionSpec) {
            '-' => ChannelDeclaration::occurrence(...$levels),
            'higher' => ChannelDeclaration::magnitude(WorseDirection::Higher, ...$levels),
            'lower' => ChannelDeclaration::magnitude(WorseDirection::Lower, ...$levels),
            default => throw new RuntimeException(\sprintf(
                'Unknown direction "%s" for channel "%s" in the fixture.',
                $directionSpec,
                $channelKey,
            )),
        };
    }

    /**
     * The third token: the levels the channel reports at.
     *
     * Required, and required to be non-empty, because a declaration cannot
     * express "no level" — see {@see ChannelDeclaration}. A fixture line that
     * omitted it would be a line the code could never produce.
     *
     * @return non-empty-list<SymbolLevel>
     */
    private static function parseLevelsSpec(string $spec, string $channelKey): array
    {
        $levels = [];

        foreach (explode(',', $spec) as $value) {
            $level = SymbolLevel::tryFrom($value);

            if ($level === null) {
                throw new RuntimeException(\sprintf(
                    'Unknown level "%s" for channel "%s" in the fixture.',
                    $value,
                    $channelKey,
                ));
            }

            $levels[] = $level;
        }

        return $levels;
    }

    /**
     * The optional fourth token. Absent means the ordinary case — a channel
     * whose findings are acceptable as debt — so that the fixture reads as a
     * list of exceptions rather than repeating the default 47 times.
     */
    private static function parseAcceptabilitySpec(?string $spec, string $channelKey): bool
    {
        if ($spec === null) {
            return false;
        }

        if ($spec === 'config-error') {
            return true;
        }

        throw new RuntimeException(\sprintf(
            'Unknown acceptability spec "%s" for channel "%s" in the fixture.',
            $spec,
            $channelKey,
        ));
    }
}
