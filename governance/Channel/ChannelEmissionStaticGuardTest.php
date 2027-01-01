<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\Channel;

use FilesystemIterator;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionException;
use ReflectionParameter;
use RuntimeException;
use SplFileInfo;

/**
 * Closes the seam {@see ChannelCoverageTest} and
 * {@see ChannelDeclarationFixtureDriftTest}
 * cannot: both compare the **declared** set against itself (the fixture) or
 * against a 12-case hand-written corpus — neither reads what a rule actually
 * *emits*. A rule whose `code:` argument drifts from its
 * `channelDeclarations()` entry (e.g. `self::NAME . '.method'` in one place,
 * `self::NAME . '.methods'` in the other, both hand-typed) passes both of
 * those guards, because the fixture was transcribed from the declaration,
 * not from the emission site.
 *
 * This guard parses every rule class's own source with `nikic/php-parser`
 * (already a project dependency; this project is itself a static analyser),
 * finds every `new Finding(...)` construction, and resolves its
 * `ruleName:`/`code:` argument expressions where they are built
 * from constants:
 *
 * - a string literal;
 * - `self::CONST` (bound to the class whose source declares the
 *   `new Finding(...)` — the abstract base, for the ~12 rules whose
 *   emission is inherited) and `static::CONST` (bound to the concrete rule
 *   class under test, matching PHP's own late-static-binding rule — verified
 *   empirically: `ReflectionMethod::invoke(null)` on a static method
 *   resolves `static::` against the class the `ReflectionClass` was
 *   constructed with, not the method's declaring class, which is exactly
 *   how {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ChannelDeclarationReader} already
 *   behaves for `channelDeclarations()`);
 * - `$this->methodName()` with no arguments, resolved by following the
 *   method to its *actual* declaring class for the concrete rule under test
 *   (dynamic dispatch, via reflection) and recursing into that method's
 *   body when it is exactly one `return <resolvable expression>;` statement
 *   — the shape every `getName()` in this codebase has;
 * - string concatenation of resolvable sub-expressions;
 * - a ternary, resolved to the union of both branches (the condition itself
 *   is never evaluated — both outcomes are real emissions on different
 *   inputs, e.g. `coupling.cbo`'s class/namespace split);
 * - a `match` expression, resolved to the union of every non-throwing arm;
 * - a local variable, resolved by finding its assignment(s) in the same
 *   method — including a `[$code, $hint] = match (...) { ... }`
 *   destructuring assignment, resolved per-arm at the destructured index
 *   (`coupling.cbo`'s class/namespace split).
 *
 * **What this deliberately does not do**: trace values across function
 * calls (beyond the one `$this->method()` hop described above), or reason
 * about which branch is reachable. Over-approximating a branch that turns
 * out unreachable only asks for one more declared channel than strictly
 * necessary; under-approximating would silently narrow the guard back to
 * the failure mode it exists to close.
 *
 * @see self::skipList() for the sites this resolver cannot evaluate at all — each
 *      must be named and justified there, or this test fails; an entry that
 *      no longer matches an actual unresolvable site fails just as loudly
 *      (see the second assertion below), so the list cannot silently rot in
 *      either direction.
 */
final class ChannelEmissionStaticGuardTest extends TestCase
{
    /** The site id {@see self::unresolvableProbeSite()} produces, spelled once. */
    private const string PROBE_SITE_ID = AbstractRule::class . '::emitProbe()#code';

    /**
     * Every entry is `"<declaringClass>::<method>()#<argName>"` — the
     * emission site whose argument expression this resolver gives up on —
     * mapped to why.
     *
     * @return array<string, string>
     */
    private static function skipList(): array
    {
        return [];
    }

    /** @var array<string, array<\PhpParser\Node\Stmt>> */
    private static array $astCache = [];

    #[Test]
    public function itRequiresEveryStaticallyResolvableEmittedChannelToBeDeclaredOrExcluded(): void
    {
        $registry = self::registry();
        $excludedKeys = self::readExcludedFixtureKeys();
        $skipList = self::skipList();

        $usedSkipEntries = [];
        $failures = [];

        foreach (self::ruleClasses() as $ruleClass) {
            foreach (self::findEmissionSites($ruleClass) as $site) {
                $ruleNames = self::resolveArgOrRecordFailure($site, 'ruleName', $ruleClass, $skipList, $usedSkipEntries, $failures);
                $codes = self::resolveArgOrRecordFailure($site, 'code', $ruleClass, $skipList, $usedSkipEntries, $failures);

                if ($ruleNames === null || $codes === null) {
                    continue;
                }

                foreach ($ruleNames as $ruleName) {
                    foreach ($codes as $code) {
                        $channel = new FindingChannel($code);
                        $key = $channel->code;

                        if ($registry->declarationFor($channel) === null && !\in_array($key, $excludedKeys, true)) {
                            $failures[] = \sprintf(
                                'Channel "%s" is statically emitted by %s (via %s::%s()) but is neither'
                                . ' declared nor recorded in excluded.txt.',
                                $key,
                                $ruleClass,
                                $site['declaringClass'],
                                $site['method'],
                            );
                        }
                    }
                }
            }
        }

        self::assertSame([], $failures, "\n" . implode("\n", $failures));

        $staleSkipEntries = array_values(array_diff(array_keys($skipList), array_keys($usedSkipEntries)));
        self::assertSame(
            [],
            $staleSkipEntries,
            \sprintf(
                'Skip-list entries no longer correspond to any actual unresolvable emission site — remove them'
                . ' (the resolver now handles them, or the code changed): %s',
                implode(', ', $staleSkipEntries),
            ),
        );
    }

    /**
     * The give-up path, proved rather than assumed.
     *
     * {@see self::skipList()} is empty and the resolver currently evaluates
     * every real emission site, so nothing in a green run ever reaches the
     * branch that turns an unresolvable argument into a failure, or the branch
     * that lets a named site through and records the entry as used. Both are
     * driven here from a hand-built site whose `code:` argument is a function
     * call — a form {@see self::resolveExpr()} deliberately does not evaluate.
     *
     * The three cases are one input read three ways: without a skip entry it
     * must fail, with its own entry it must pass and mark the entry used, and
     * with somebody else's entry it must fail and leave that entry unused —
     * which is what makes the stale-entry assertion above able to fire at all.
     */
    #[Test]
    public function itRefusesAnEmissionSiteWhoseArgumentItCannotEvaluate(): void
    {
        $usedSkipEntries = [];
        $failures = [];

        $resolved = self::resolveArgOrRecordFailure(
            self::unresolvableProbeSite(),
            'code',
            AbstractRule::class,
            [],
            $usedSkipEntries,
            $failures,
        );

        self::assertNull($resolved);
        self::assertSame([], $usedSkipEntries);
        self::assertCount(1, $failures);
        self::assertStringContainsString('add "' . self::PROBE_SITE_ID . '" to skipList() with a reason', $failures[0]);
    }

    #[Test]
    public function itLetsASkipListEntryAnswerForThatSiteAndRecordsItAsUsed(): void
    {
        $usedSkipEntries = [];
        $failures = [];

        $resolved = self::resolveArgOrRecordFailure(
            self::unresolvableProbeSite(),
            'code',
            AbstractRule::class,
            [self::PROBE_SITE_ID => 'a hand-built probe, not a real site'],
            $usedSkipEntries,
            $failures,
        );

        self::assertNull($resolved);
        self::assertSame([], $failures);
        self::assertSame([self::PROBE_SITE_ID => true], $usedSkipEntries);
    }

    #[Test]
    public function itLeavesASkipListEntryForAnotherSiteUnusedAndStillRefuses(): void
    {
        $usedSkipEntries = [];
        $failures = [];

        self::resolveArgOrRecordFailure(
            self::unresolvableProbeSite(),
            'code',
            AbstractRule::class,
            ['Some\\Other\\Class::emit()#code' => 'names a site this run never reaches'],
            $usedSkipEntries,
            $failures,
        );

        self::assertSame([], $usedSkipEntries, 'A skip entry naming another site must stay unused, or it can never read as stale.');
        self::assertCount(1, $failures);
    }

    /**
     * @return array{declaringClass: class-string, method: string, file: string, line: int, args: array<string, Expr>, methodNode: ClassMethod}
     */
    private static function unresolvableProbeSite(): array
    {
        return [
            'declaringClass' => AbstractRule::class,
            'method' => 'emitProbe',
            'file' => 'probe',
            'line' => 1,
            'args' => [
                'ruleName' => new String_('probe.rule'),
                'code' => new Expr\FuncCall(new Name('strtoupper'), [new Arg(new Variable('unknown'))]),
            ],
            'methodNode' => new ClassMethod('emitProbe'),
        ];
    }

    /**
     * The floor the guard above lacks.
     *
     * `itRequiresEveryStaticallyResolvableEmittedChannelToBeDeclaredOrExcluded()` reports
     * only on sites it found: with a detector that matches nothing it asserts
     * twice on empty arrays and reports PASS. Measured, that is not a
     * hypothetical — `src/` holds dozens of constructions, and a detector
     * naming the pre-rename class name would have inspected none of them.
     *
     * So the number of constructions the parser sees is checked against the
     * same number counted by a second, deliberately dumber route: PHP's own
     * tokenizer, walking `T_NEW` followed by a name. Neither route can be the
     * other's oracle — one is `nikic/php-parser` plus the guard's own
     * predicate, the other is `token_get_all()` — and both are compared per
     * file, so a detector that stops matching is a red test rather than a
     * silent zero.
     *
     * The second half of the accounting is where the construction lives. A
     * construction reached by no rule class is outside the guard's promise
     * entirely, and that is a fact worth naming rather than one worth
     * discovering later: every such file is listed in
     * {@see self::delegatedEmitters()} with a reason, a listed file that
     * constructs nothing fails as loudly as an unlisted one that does, and a
     * file the traversal *does* reach must have every one of its constructions
     * inspected — not merely one.
     */
    #[Test]
    public function itRequiresEveryFindingConstructionInSourceToBeInspectedOrDeclaredDelegated(): void
    {
        $byTokens = self::constructionCountsByToken();
        $byParser = self::constructionCountsByParser();

        self::assertSame(
            $byParser,
            $byTokens,
            'The guard\'s php-parser detector and an independent token scan disagree about where'
            . ' a finding is constructed. Either the detector no longer matches the construction'
            . ' idiom, or the token scan has to be taught the new one — a disagreement is never'
            . ' the safe direction, because the detector matching nothing is what makes this'
            . ' guard pass on an empty set.',
        );

        self::assertNotSame(
            [],
            $byTokens,
            'No finding construction was found anywhere in src/. Findings are still published, so the'
            . ' construction idiom moved (a factory, a named constructor) and this guard now inspects'
            . ' nothing. Teach both routes the new idiom.',
        );

        $inspectedSites = [];

        foreach (self::ruleClasses() as $ruleClass) {
            foreach (self::findEmissionSites($ruleClass) as $site) {
                $inspectedSites[$site['file']][$site['line']] = true;
            }
        }

        $delegated = self::delegatedEmitters();
        $failures = [];

        foreach ($byTokens as $file => $constructions) {
            if (isset($delegated[$file])) {
                continue;
            }

            $inspected = \count($inspectedSites[$file] ?? []);

            if ($inspected === $constructions) {
                continue;
            }

            $failures[] = \sprintf(
                '%s constructs %d finding(s) but the guard inspected %d of them — reachable from no rule'
                . ' class, or reached only past a construction it stopped at. Name it in delegatedEmitters()'
                . ' with the reason, or make it reachable.',
                $file,
                $constructions,
                $inspected,
            );
        }

        foreach ($delegated as $file => $reason) {
            if (!isset($byTokens[$file])) {
                $failures[] = \sprintf(
                    '%s is named in delegatedEmitters() ("%s") but constructs no finding — the file moved,'
                    . ' was renamed, or stopped emitting. Remove the entry.',
                    $file,
                    $reason,
                );
            }
        }

        self::assertSame([], $failures, "\n" . implode("\n", $failures));
    }

    /**
     * The two argument names the resolver reads are the constructor's own.
     *
     * A stale argument-name literal fails loudly today — a missing argument is
     * recorded as a failure — but only as long as the argument is *named* at
     * the emission site. Asserting the names against the constructor keeps the
     * two spellings from drifting apart in the first place, and says which
     * literal is wrong when they do.
     */
    #[Test]
    public function itResolvesOnlyArgumentNamesThatMatchTheFindingConstructorsParameters(): void
    {
        $constructor = (new ReflectionClass(Finding::class))->getConstructor();
        self::assertNotNull($constructor);

        $parameters = array_map(
            static fn(ReflectionParameter $parameter): string => $parameter->getName(),
            $constructor->getParameters(),
        );

        foreach (['ruleName', 'code'] as $argName) {
            self::assertContains(
                $argName,
                $parameters,
                \sprintf(
                    'The guard resolves the "%s" argument of a finding construction, but the constructor has no'
                    . ' such parameter — the resolver reads an argument name that can never be present.',
                    $argName,
                ),
            );
        }
    }

    /**
     * Files that construct a finding outside any rule class's own inheritance
     * chain, and are therefore outside this guard's promise, mapped to why.
     *
     * An entry is a statement that these channels are covered elsewhere or not
     * at all — not that they need no cover.
     *
     * @return array<string, string>
     */
    private static function delegatedEmitters(): array
    {
        return [
            'src/Analysis/Evidence/CircularDependency/CycleFinding.php' =>
                'CircularDependencyRule delegates its prepared cycle message and occurrence projection here; CircularDependencyRuleTest pins the emitted channel and identity.',
            'src/Analysis/Evidence/CircularDependency/Edge/SiteFinding.php' =>
                'CircularDependencyRule delegates individual site projection here; AcceptedCyclesTest pins the channel and retained identities across component merges.',
            'src/Analysis/Evidence/Coupling/UnmatchedFramework/UnmatchedFrameworkFinding.php' =>
                'UnmatchedFrameworkNamespaceRule delegates its unbound selector finding here; its owning test pins the channel and selector occurrence.',
            'src/Analysis/Evidence/Coupling/NamespaceLimit/LimitMiss.php' =>
                'CboLimitValidator and EfferentLimitValidator delegate selector misses through LimitAudit; EfferentLimitIntegrationTest checks the channels and baseline identity.',
            'src/Analysis/Evidence/Cohesion/LcomExcludedMethods.php' =>
                'LcomRule delegates its unmatched-exclusion channel here; the scanner follows rule inheritance'
                . ' rather than helper calls. LcomRuleTest checks the emitted channel, declaration and scope.',
            'src/Analysis/Evidence/CodeSmell/CodeSmellFinding.php' =>
                'AbstractCodeSmellRule hands a collected entry to this value object, which builds the finding;'
                . ' the resolver follows constructions declared on a rule chain, not one method call further.',
            'src/Analysis/Evidence/Security/DirectSinks/SecurityPatternFinding.php' =>
                'The same shape for AbstractSecurityPatternRule.',
            'src/Analysis/Evidence/ComputedMetrics/Finding/ComputedMetricFindingBuilder.php' =>
                'ComputedMetricRule delegates construction to this builder, and a computed channel is named by'
                . ' user configuration rather than by a constant this resolver could read.',
            'src/Analysis/Policy/Architecture/LayerEdge/LayerEdgeFinding.php' =>
                'LayerViolationRule, InternalAccessRule, ContractLeakRule and GroupCycleRule share physical dependency finding construction.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/ViewRefinementDiagnostic.php' =>
                'LayerDeclarationValidator judges containment between prepared views.',
            'src/Analysis/Policy/Architecture/UnassignedClass/UnassignedClassSummary.php' =>
                'UnassignedClassRule delegates to this summary.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/UnmatchedExcludeDiagnostic.php' =>
                'LayerDeclarationRule delegates architecture.unmatched-exclude here; the channel name arrives as an'
                . ' argument rather than a constant on this class, so the resolver has nothing to read even'
                . ' if it followed the call.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/DoubtedAssignmentDiagnostic.php' =>
                'LayerDeclarationRule delegates architecture.doubted-assignment here, the same shape as'
                . ' UnmatchedExcludeDiagnostic above.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/LayerOverlapDiagnostic.php' =>
                'LayerDeclarationRule delegates partial non-pattern precedence findings here.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/UnmatchedTypeDiagnostic.php' =>
                'LayerDeclarationRule delegates architecture.unmatched-type findings here.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/RequiredRoot/StaleRootException.php' =>
                'LayerDeclarationRule delegates stale exceptions to the per-file coverage check.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/RequiredRoot/RootAnswer.php' =>
                'LayerDeclarationValidator publishes each proven required directory, selection or placement breach.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/DeclaredLayerReachability.php' =>
                'Reached from LayerDeclarationValidator, a configuration validator rather than a rule, so no'
                . ' rule class chain leads here at all.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/PotentialShadowDiagnostic.php' =>
                'Reached from LayerDeclarationValidator, like DeclaredLayerReachability above.',
            'src/Analysis/Policy/Architecture/LayerDeclaration/TemplateInstanceDiagnostic.php' =>
                'Reached from LayerDeclarationValidator, like DeclaredLayerReachability above.',
            'src/Analysis/Policy/Inline/Directive/InlineDirectiveValidator.php' =>
                'A configuration validator, like the one above.',
            'src/Analysis/Run/ExcludeBinding/UnmatchedExcludeFinding.php' =>
                'UnmatchedExcludeRule names the channel but cannot emit it: what an exclude pattern bound to is'
                . ' known during file discovery, before rules run, so the finding is assembled here and no rule'
                . ' class chain leads to this construction.',
            'src/Analysis/Run/ExcludeBinding/UnjudgedExcludeFinding.php' =>
                'The second shape of the same channel, for the pattern the walk could not judge; the audit'
                . ' delegates to it, and it is off the rule chain for the same reason the audit is.',
            'src/Analysis/Finding/SuppressionBinding/UnboundSuppressionFinding.php' =>
                'UnboundSuppressionRule names the three channels but cannot emit them: whether a suppression'
                . ' value bound to anything is known only after the run, at the reporting seam, so the findings'
                . ' are assembled here and no rule class chain leads to this construction.',
            'src/Analysis/Policy/Baseline/EntryBinding/UnusedEntryFinding.php' =>
                'Baseline usage is audited after measurement at the reporting seam, outside the rule chain;'
                . ' UnusedEntryAuditTest checks its emitted channel and project scope.',
            'src/Analysis/Policy/Inline/Directive/Audit/StaleDirectiveFinding.php' =>
                'The shape of the stale-directive finding, built for the usage accounting the policy state'
                . ' delegates to and which UnusedDirectiveRule consults; the construction sits there, not'
                . ' on the rule chain.',
        ];
    }

    /**
     * Every `new <Finding>` in `src/`, counted with PHP's tokenizer.
     *
     * Deliberately independent of `nikic/php-parser` and of the guard's own
     * predicate: an oracle that shares the machinery it checks proves that the
     * machinery agrees with itself.
     *
     * @return array<string, int> relative path => constructions, files without one omitted
     */
    private static function constructionCountsByToken(): array
    {
        $shortName = self::shortNameOf(Finding::class);
        $counts = [];

        foreach (self::sourceFiles() as $relative => $absolute) {
            $tokens = token_get_all(self::contentsOf($absolute));
            $count = 0;
            $afterNew = false;

            foreach ($tokens as $token) {
                if (\is_array($token) && \in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                    continue;
                }

                if (\is_array($token) && $token[0] === \T_NEW) {
                    $afterNew = true;

                    continue;
                }

                if ($afterNew
                    && \is_array($token)
                    && \in_array($token[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)
                ) {
                    $segments = explode('\\', $token[1]);

                    if (end($segments) === $shortName) {
                        ++$count;
                    }
                }

                $afterNew = false;
            }

            if ($count > 0) {
                $counts[$relative] = $count;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * The same count, taken with the parser and the very predicate the guard
     * resolves emission sites with.
     *
     * @return array<string, int>
     */
    private static function constructionCountsByParser(): array
    {
        $finder = new NodeFinder();
        $parser = (new ParserFactory())->createForHostVersion();
        $counts = [];

        // The census visits every file once. Cache only the subsequent targeted lookups.
        foreach (self::sourceFiles() as $relative => $absolute) {
            /** @var list<New_> $newNodes */
            $newNodes = $finder->findInstanceOf($parser->parse(self::contentsOf($absolute)) ?? [], New_::class);
            $count = 0;

            foreach ($newNodes as $new) {
                if (self::isFindingConstruction($new)) {
                    ++$count;
                }
            }

            if ($count > 0) {
                $counts[$relative] = $count;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @return array<string, string> relative path => absolute path
     */
    private static function sourceFiles(): array
    {
        $root = self::projectRoot();
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            \assert($file instanceof SplFileInfo);

            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), \strlen($root) + 1)] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    /** @param class-string $class */
    private static function relativeFileOf(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();

        if ($file === false) {
            throw new RuntimeException(\sprintf('%s has no source file.', $class));
        }

        return substr($file, \strlen(self::projectRoot()) + 1);
    }

    private static function projectRoot(): string
    {
        return \dirname(__DIR__, 2);
    }

    /**
     * @param array{declaringClass: class-string, method: string, file: string, line: int, args: array<string, Expr>, methodNode: ClassMethod} $site
     * @param class-string $ruleClass
     * @param array<string, string> $skipList
     * @param array<string, true> $usedSkipEntries
     * @param list<string> $failures
     *
     * @return ?list<string>
     */
    private static function resolveArgOrRecordFailure(
        array $site,
        string $argName,
        string $ruleClass,
        array $skipList,
        array &$usedSkipEntries,
        array &$failures,
    ): ?array {
        $expr = $site['args'][$argName] ?? null;

        if ($expr === null) {
            $failures[] = \sprintf(
                '%s::%s() constructs a Finding with no "%s" argument.',
                $site['declaringClass'],
                $site['method'],
                $argName,
            );

            return null;
        }

        $resolved = self::resolveExpr($expr, $site['declaringClass'], $ruleClass, $site['methodNode']);

        if ($resolved !== null) {
            return $resolved;
        }

        $siteId = \sprintf('%s::%s()#%s', $site['declaringClass'], $site['method'], $argName);

        if (isset($skipList[$siteId])) {
            $usedSkipEntries[$siteId] = true;

            return null;
        }

        $failures[] = \sprintf(
            'Cannot statically resolve %s at %s::%s() (concrete rule %s) — extend the resolver, or add'
            . ' "%s" to skipList() with a reason.',
            $argName,
            $site['declaringClass'],
            $site['method'],
            $ruleClass,
            $siteId,
        );

        return null;
    }

    /**
     * @return list<class-string>
     */
    private static function ruleClasses(): array
    {
        $registry = (new ContainerFactory())->create()->get(RuleRegistryInterface::class);
        \assert($registry instanceof RuleRegistryInterface);

        return $registry->getClasses();
    }

    private static function registry(): ChannelDeclarationRegistryInterface
    {
        $registry = (new ContainerFactory())->create()->get(ChannelDeclarationRegistryInterface::class);
        \assert($registry instanceof ChannelDeclarationRegistryInterface);

        return $registry;
    }

    /**
     * Reads constructions on the concrete rule and its subject-owned bases.
     * AbstractRule's shared threshold emitter participates only when that
     * chain calls thresholdFinding(); unrelated multi-channel rules do not
     * emit their producer name merely because they inherit the helper.
     *
     * @param class-string $ruleClass
     *
     * @return list<array{declaringClass: class-string, method: string, file: string, line: int, args: array<string, Expr>, methodNode: ClassMethod}>
     */
    private static function findEmissionSites(string $ruleClass): array
    {
        $current = $ruleClass;
        $sites = [];
        $usesThresholdFinding = false;
        $finder = new NodeFinder();

        while ($current !== false && $current !== AbstractRule::class) {
            array_push($sites, ...self::findFindingSitesDeclaredOn($current));
            $classNode = self::findClassNode($current);
            if ($classNode !== null) {
                /** @var list<MethodCall> $calls */
                $calls = $finder->findInstanceOf($classNode, MethodCall::class);
                foreach ($calls as $call) {
                    if ($call->var instanceof Variable && $call->var->name === 'this'
                        && $call->name instanceof Identifier && $call->name->toString() === 'thresholdFinding'
                    ) {
                        $usesThresholdFinding = true;
                    }
                }
            }

            $current = get_parent_class($current);
        }

        if ($usesThresholdFinding) {
            array_push($sites, ...self::findFindingSitesDeclaredOn(AbstractRule::class));
        }

        return $sites;
    }

    /**
     * @param class-string $class
     *
     * @return list<array{declaringClass: class-string, method: string, file: string, line: int, args: array<string, Expr>, methodNode: ClassMethod}>
     */
    private static function findFindingSitesDeclaredOn(string $class): array
    {
        $classNode = self::findClassNode($class);

        if ($classNode === null) {
            return [];
        }

        $finder = new NodeFinder();
        $sites = [];

        foreach ($classNode->getMethods() as $method) {
            /** @var list<New_> $newNodes */
            $newNodes = $finder->findInstanceOf($method, New_::class);

            foreach ($newNodes as $new) {
                if (!self::isFindingConstruction($new)) {
                    continue;
                }

                $args = [];
                foreach ($new->args as $arg) {
                    if ($arg instanceof Arg && $arg->name instanceof Identifier) {
                        $args[$arg->name->toString()] = $arg->value;
                    }
                }

                $sites[] = [
                    'declaringClass' => $class,
                    'method' => $method->name->toString(),
                    'file' => self::relativeFileOf($class),
                    'line' => $new->getStartLine(),
                    'args' => $args,
                    'methodNode' => $method,
                ];
            }
        }

        return $sites;
    }

    /**
     * The construction the resolver looks for, named by reflection rather than
     * spelled out.
     *
     * A literal here is the guard's silent failure mode, not a cosmetic detail:
     * with a stale short name nothing matches, every rule yields zero emission
     * sites, and both assertions of the main test compare empty arrays. The
     * short name now comes from the class itself, so a rename cannot leave this
     * detector behind, and
     * {@see self::itRequiresEveryFindingConstructionInSourceToBeInspectedOrDeclaredDelegated()}
     * measures the detector against an independent count so a detector that
     * matches nothing is loud rather than green.
     */
    private static function isFindingConstruction(New_ $new): bool
    {
        return $new->class instanceof Name && $new->class->getLast() === self::shortNameOf(Finding::class);
    }

    /** @param class-string $class */
    private static function shortNameOf(string $class): string
    {
        return (new ReflectionClass($class))->getShortName();
    }

    /**
     * @param class-string $class
     */
    private static function findClassNode(string $class): ?Class_
    {
        $reflection = new ReflectionClass($class);
        $file = $reflection->getFileName();

        if ($file === false) {
            return null;
        }

        $ast = self::parsedFile($file);
        $finder = new NodeFinder();
        $shortName = $reflection->getShortName();

        /** @var list<Class_> $classNodes */
        $classNodes = $finder->findInstanceOf($ast, Class_::class);

        foreach ($classNodes as $classNode) {
            if ($classNode->name !== null && $classNode->name->toString() === $shortName) {
                return $classNode;
            }
        }

        return null;
    }

    /**
     * @return array<\PhpParser\Node\Stmt>
     */
    private static function parsedFile(string $file): array
    {
        if (!isset(self::$astCache[$file])) {
            $parser = (new ParserFactory())->createForHostVersion();
            self::$astCache[$file] = $parser->parse(self::contentsOf($file)) ?? [];
        }

        return self::$astCache[$file];
    }

    private static function contentsOf(string $file): string
    {
        $contents = file_get_contents($file);

        if ($contents === false) {
            throw new RuntimeException(\sprintf('Could not read %s.', $file));
        }

        return $contents;
    }

    /**
     * Resolves an expression to every string value it can statically
     * produce, or null when it is not one of the shapes this guard
     * understands. `$selfClass` is the class whose source text declares
     * `$expr` (binds `self::`); `$staticClass` is the concrete rule class
     * under test (binds `static::` and dynamic `$this->` dispatch).
     *
     * @param class-string $selfClass
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveExpr(Expr $expr, string $selfClass, string $staticClass, ClassMethod $scope): ?array
    {
        if ($expr instanceof String_) {
            return [$expr->value];
        }

        if ($expr instanceof ClassConstFetch) {
            return self::resolveClassConstFetch($expr, $selfClass, $staticClass);
        }

        if ($expr instanceof Concat) {
            $left = self::resolveExpr($expr->left, $selfClass, $staticClass, $scope);
            $right = self::resolveExpr($expr->right, $selfClass, $staticClass, $scope);

            if ($left === null || $right === null) {
                return null;
            }

            $result = [];
            foreach ($left as $l) {
                foreach ($right as $r) {
                    $result[] = $l . $r;
                }
            }

            return array_values(array_unique($result));
        }

        if ($expr instanceof Ternary) {
            $ifExpr = $expr->if ?? $expr->cond;
            $ifResolved = self::resolveExpr($ifExpr, $selfClass, $staticClass, $scope);
            $elseResolved = self::resolveExpr($expr->else, $selfClass, $staticClass, $scope);

            if ($ifResolved === null || $elseResolved === null) {
                return null;
            }

            return array_values(array_unique([...$ifResolved, ...$elseResolved]));
        }

        if ($expr instanceof Match_) {
            return self::resolveMatchArms($expr, $selfClass, $staticClass, $scope, null);
        }

        if ($expr instanceof MethodCall) {
            return self::resolveMethodCall($expr, $staticClass);
        }

        if ($expr instanceof StaticCall) {
            return self::resolveStaticCall($expr, $staticClass);
        }

        if ($expr instanceof Variable && \is_string($expr->name)) {
            return self::resolveVariable($expr->name, $selfClass, $staticClass, $scope);
        }

        return null;
    }

    /**
     * @param class-string $selfClass
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveClassConstFetch(ClassConstFetch $expr, string $selfClass, string $staticClass): ?array
    {
        if (!$expr->class instanceof Name || !$expr->name instanceof Identifier) {
            return null;
        }

        $targetClass = match ($expr->class->toString()) {
            'self' => $selfClass,
            'static' => $staticClass,
            default => null,
        };

        if ($targetClass === null) {
            return null;
        }

        $constName = $expr->name->toString();
        $reflection = new ReflectionClass($targetClass);

        if (!$reflection->hasConstant($constName)) {
            return null;
        }

        $value = $reflection->getConstant($constName);

        return \is_string($value) ? [$value] : null;
    }

    /**
     * Resolves `$this->methodName()` (no args) by following it to its
     * actual declaring class for the concrete rule under test — dynamic
     * dispatch, exactly as PHP itself would resolve the call — and
     * recursing into that method's body when it is exactly one
     * `return <expr>;` statement.
     *
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveMethodCall(MethodCall $expr, string $staticClass): ?array
    {
        if (!$expr->var instanceof Variable || $expr->var->name !== 'this') {
            return null;
        }

        if (!$expr->name instanceof Identifier || $expr->args !== []) {
            return null;
        }

        return self::resolveNoArgCall($expr->name->toString(), $staticClass);
    }

    /**
     * The same for `static::methodName()` (no args), and **only** for it.
     *
     * A rule family whose shared base builds the finding reaches its own name
     * through a static hook rather than through `$this`, because the base also
     * needs it in `channelDeclarations()`, which is static. `static::` is late
     * static binding, so resolving it against the concrete rule under test is
     * PHP's own rule and the guard follows it exactly.
     *
     * `self::` is deliberately **not** accepted. PHP binds it to the class
     * whose source contains the call and ignores an override, so resolving it
     * the same way would let the guard check the subclass's name while the
     * runtime publishes the base's — a guard reporting a channel that is never
     * emitted, and missing the one that is. Refusing it makes the guard
     * stricter than the code rather than more permissive: an emission written
     * with `self::` fails here as unresolvable, which is a failure, not a
     * shrug. (Measured: with a base `emit()` returning `self::n()` and a child
     * overriding `n()`, PHP prints the base's value while reflection's
     * declaring class is the child.)
     *
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveStaticCall(StaticCall $expr, string $staticClass): ?array
    {
        if (!$expr->class instanceof Name || $expr->class->toString() !== 'static') {
            return null;
        }

        if (!$expr->name instanceof Identifier || $expr->args !== []) {
            return null;
        }

        return self::resolveNoArgCall($expr->name->toString(), $staticClass);
    }

    /**
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveNoArgCall(string $methodName, string $staticClass): ?array
    {
        try {
            $declaringClass = (new ReflectionClass($staticClass))->getMethod($methodName)->getDeclaringClass()->getName();
        } catch (ReflectionException) {
            return null;
        }

        $classNode = self::findClassNode($declaringClass);

        if ($classNode === null) {
            return null;
        }

        $methodNode = null;
        foreach ($classNode->getMethods() as $candidate) {
            if ($candidate->name->toString() === $methodName) {
                $methodNode = $candidate;
                break;
            }
        }

        if ($methodNode === null || $methodNode->stmts === null || \count($methodNode->stmts) !== 1) {
            return null;
        }

        $onlyStmt = $methodNode->stmts[0];

        if (!$onlyStmt instanceof Return_ || $onlyStmt->expr === null) {
            return null;
        }

        return self::resolveExpr($onlyStmt->expr, $declaringClass, $staticClass, $methodNode);
    }

    /**
     * @param class-string $selfClass
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveVariable(string $name, string $selfClass, string $staticClass, ClassMethod $scope): ?array
    {
        $finder = new NodeFinder();
        /** @var list<Assign> $assigns */
        $assigns = $finder->findInstanceOf($scope, Assign::class);

        $values = [];
        $foundAny = false;

        foreach ($assigns as $assign) {
            if ($assign->var instanceof Variable && $assign->var->name === $name) {
                $foundAny = true;
                $resolved = self::resolveExpr($assign->expr, $selfClass, $staticClass, $scope);

                if ($resolved === null) {
                    return null;
                }

                $values = [...$values, ...$resolved];

                continue;
            }

            if ($assign->var instanceof Array_ || $assign->var instanceof List_) {
                $index = self::destructureIndexOf($assign->var, $name);

                if ($index === null) {
                    continue;
                }

                $foundAny = true;

                if (!$assign->expr instanceof Match_) {
                    return null;
                }

                $resolved = self::resolveMatchArms($assign->expr, $selfClass, $staticClass, $scope, $index);

                if ($resolved === null) {
                    return null;
                }

                $values = [...$values, ...$resolved];
            }
        }

        if (!$foundAny) {
            return null;
        }

        return array_values(array_unique($values));
    }

    private static function destructureIndexOf(Array_|List_ $target, string $name): ?int
    {
        foreach ($target->items as $index => $item) {
            if ($item !== null && $item->value instanceof Variable && $item->value->name === $name) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Resolves every non-throwing arm of a `match` expression, optionally
     * reading a fixed tuple position out of each arm's body (for a
     * destructuring assignment like `[$code, $hint] = match (...) {...}`).
     *
     * @param class-string $selfClass
     * @param class-string $staticClass
     *
     * @return ?list<string>
     */
    private static function resolveMatchArms(
        Match_ $match,
        string $selfClass,
        string $staticClass,
        ClassMethod $scope,
        ?int $tupleIndex,
    ): ?array {
        $values = [];

        foreach ($match->arms as $arm) {
            if ($arm->body instanceof Throw_) {
                continue;
            }

            $bodyExpr = $arm->body;

            if ($tupleIndex !== null) {
                if (!$bodyExpr instanceof Array_) {
                    return null;
                }

                $item = $bodyExpr->items[$tupleIndex] ?? null;

                if ($item === null) {
                    return null;
                }

                $bodyExpr = $item->value;
            }

            $resolved = self::resolveExpr($bodyExpr, $selfClass, $staticClass, $scope);

            if ($resolved === null) {
                return null;
            }

            $values = [...$values, ...$resolved];
        }

        return array_values(array_unique($values));
    }

    /**
     * Duplicated from {@see ChannelCoverageTest} deliberately: both tests
     * read the same fixture for the same reason, but sharing the helper
     * would couple two otherwise-independent guards through a third file.
     *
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
            $channelKey = $parts === false ? $line : $parts[0];
            $keys[] = trim($channelKey);
        }

        return $keys;
    }
}
