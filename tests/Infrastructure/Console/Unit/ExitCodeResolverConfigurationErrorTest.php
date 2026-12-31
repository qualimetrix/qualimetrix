<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitCodeResolver;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\ExitPolicy;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\RunVerdict;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;

/**
 * A configuration error does not go through `fail_on` at all.
 *
 * The rejected design said "its severity must be at least Warning", which
 * reads like a fix and is not one: the default `fail_on` is `error`, so a
 * Warning never reaches the threshold and the build stays green. These cases
 * pin the model that replaced it — the comparison is skipped, not tuned —
 * across every setting of `fail_on`, including `none`, which is the one a
 * user reaches for precisely to stop being told about findings.
 */
#[CoversClass(ExitCodeResolver::class)]
#[CoversClass(RunVerdict::class)]
final class ExitCodeResolverConfigurationErrorTest extends TestCase
{
    private const string CHANNEL = 'architecture.coverage-gap';

    #[Test]
    public function itGivesStrictEvidencePrecedenceOverKnownValidatorBreaches(): void
    {
        $error = self::finding(Severity::Error);
        $resolver = self::resolver();
        $none = new ExitPolicy(false);
        self::assertSame(4, $resolver->resolve([$error], null, $none, static fn(): bool => false)->exitCode);
        self::assertSame(4, $resolver->resolve([], null, $none, static fn(): bool => false)->exitCode);
        self::assertSame(2, $resolver->resolve([$error], null, $none)->exitCode);
        self::assertSame(0, $resolver->resolve([], null, $none)->exitCode);
        self::assertSame(Severity::Error->getExitCode(), $resolver->resolve([$error], null, $none, static fn(): bool => true)->exitCode);
    }

    #[Test]
    public function itFailsTheRunOnAConfigurationErrorWhateverFailOnSays(): void
    {
        $resolver = self::resolver();
        $findings = [self::finding(Severity::Error)];

        foreach ([null, new ExitPolicy(Severity::Warning), new ExitPolicy(Severity::Error), new ExitPolicy(false)] as $policy) {
            self::assertNotSame(
                0,
                $resolver->resolve($findings, null, $policy)->exitCode,
                'A configuration error must fail the run regardless of the fail_on setting, including "none".',
            );
        }
    }

    /**
     * The same finding on an ordinary channel is exactly what `fail_on:
     * none` is for — without this, the case above would pass for a resolver
     * that simply ignored `fail_on` altogether.
     */
    #[Test]
    public function itStillHonoursFailOnForAnOrdinaryDebtFinding(): void
    {
        $findings = [self::finding(Severity::Error, 'code-smell.goto')];

        self::assertSame(0, self::resolver()->resolve($findings, null, new ExitPolicy(false))->exitCode);
        self::assertNotSame(0, self::resolver()->resolve($findings, null, null)->exitCode);
    }

    #[Test]
    public function itNamesAConfigurationErrorApartFromTheFindingsFailOnDecides(): void
    {
        $error = self::finding(Severity::Warning);
        $goto = self::finding(Severity::Warning, 'code-smell.goto');
        $policy = new ExitPolicy(null, ['code-smell.goto' => Severity::Warning]);

        $alone = self::resolver()->resolve([$error], null, $policy);
        self::assertSame(2, $alone->exitCode);
        self::assertCount(2, $alone->explanation);
        self::assertSame('1 configuration error fails this run, whatever fail_on says:', $alone->explanation[0]);
        self::assertStringStartsWith('  ' . self::CHANNEL . '  ', $alone->explanation[1]);

        $both = self::resolver()->resolve([$goto, $error], null, $policy);
        self::assertSame(2, $both->exitCode);
        self::assertSame($alone->explanation, \array_slice($both->explanation, 0, 2));
        self::assertSame('1 finding fails this run under fail_on:', $both->explanation[2]);
        self::assertStringStartsWith('  code-smell.goto  ', $both->explanation[3]);
        self::assertCount(4, $both->explanation);
    }

    #[Test]
    public function itFailsOnAConfigurationErrorASelectorSwitchesOff(): void
    {
        $verdict = self::resolver()->resolve([self::finding(Severity::Warning)], null, new ExitPolicy(false, [self::CHANNEL => false]));

        self::assertSame(2, $verdict->exitCode);
        self::assertStringContainsString('1 configuration error fails', $verdict->explanation[0]);
    }

    #[Test]
    public function itTakesTheHighestSeverityAmongTheFailingFindings(): void
    {
        $policy = new ExitPolicy(null, ['code-smell.goto' => Severity::Warning]);
        $warning = self::finding(Severity::Warning, 'code-smell.goto');

        self::assertSame(1, self::resolver()->resolve([$warning], null, $policy)->exitCode);
        self::assertSame(2, self::resolver()->resolve([$warning, self::finding(Severity::Error, 'complexity.ccn'), $warning], null, $policy)->exitCode);
    }

    #[Test]
    public function itExplainsNothingAboutAnIncompleteRun(): void
    {
        $verdict = self::resolver()->resolve(
            [self::finding(Severity::Warning), self::finding(Severity::Error, 'code-smell.goto')],
            new ReportCoverage(discovered: 2, analyzed: 1, generatedExcluded: 0, failed: 1),
            new ExitPolicy(null, ['code-smell.goto' => Severity::Warning]),
        );

        self::assertSame(4, $verdict->exitCode);
        self::assertSame([], $verdict->explanation);
    }

    /**
     * The severity floor, enforced where it can actually be observed rather
     * than asserted in prose: a producer that reported a configuration error
     * as `Info` would be printing a weight the finding does not have, since
     * the run fails on it either way.
     */
    #[Test]
    public function itRefusesAConfigurationErrorReportedBelowWarning(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('severity "info"');

        self::resolver()->resolve([self::finding(Severity::Info)], null, null);
    }

    private static function resolver(): ExitCodeResolver
    {
        $registry = StubChannelDeclarationRegistry::withDefaults();
        $registry->declare(
            self::CHANNEL,
            ChannelDeclaration::occurrence(SymbolLevel::Class_)->asConfigurationError(),
        );

        return new ExitCodeResolver($registry);
    }

    private static function finding(Severity $severity, string $channel = self::CHANNEL): Finding
    {
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: $channel,
            code: $channel,
            message: 'finding',
            severity: $severity,
        );
    }
}
