<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(CheckCommand::class)]
final class StrictPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function policyCases(): iterable
    {
        yield 'foreign earlier' => ['earlier', 4];
        yield 'foreign later' => ['later', 4];
        yield 'foreign direct write' => ['direct', 5];
        yield 'matching validator' => ['matched', 2];
        yield 'uncertain validator' => ['unknown', 4];
        yield 'only ledger' => ['ledger', 5];
        yield 'only validator' => ['validator', 5];
        yield 'different finding' => ['different', 5];
        yield 'different multiplicity' => ['duplicate', 5];
        yield 'two audit findings from rule' => ['rule-audit', 5];
        yield 'both rule and validator' => ['mixed-audit', 5];
        yield 'filtered audit' => ['filtered-audit', 0];
        yield 'ordinary excess' => ['ordinary', 0];
    }

    #[Test]
    #[DataProvider('policyCases')]
    public function itBindsAnswersToTheirExecutingOwnerAndReturnedValidatorFindings(string $mode, int $exit): void
    {
        $directory = sys_get_temp_dir() . '/qmx-strict-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $before = getcwd();
        self::assertNotFalse($before);
        try {
            chdir($directory);
            file_put_contents('Demo.php', '<?php class Demo {}');
            file_put_contents('qmx.yaml', "paths: [Demo.php]\n");
            $container = (new ContainerFactory())->configure();
            $container->register(AuditFixtureRule::class, AuditFixtureRule::class)->setArgument('$mode', $mode)->addTag('qmx.rule');
            $container->register(AuditFixtureValidator::class, AuditFixtureValidator::class)->setArgument('$mode', $mode)->addTag('qmx.configuration_validator');
            if (\in_array($mode, ['earlier', 'later', 'direct'], true)) {
                $class = $mode === 'later' ? LateFixtureRule::class : EarlyFixtureRule::class;
                $container->register($class, $class)->setArgument('$mode', $mode)->addTag('qmx.rule');
            }
            $container->compile();
            $command = $container->get(CheckCommand::class);
            self::assertInstanceOf(CheckCommand::class, $command);
            $tester = new CommandTester($command);
            $selection = $mode === 'filtered-audit' ? ['--disable-rule' => ['fixture.audit']] : ['--strict-policy' => true];
            $status = $tester->execute([...$selection, '--format' => 'json', '--format-opt' => ['violations=1'], '--no-cache' => true, '--workers' => '0', '--no-progress' => true, '--fail-on' => 'none'], ['capture_stderr_separately' => true]);
            self::assertSame($exit, $status, $tester->getDisplay() . $tester->getErrorOutput());
            $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            if ($exit === 5) {
                self::assertStringContainsString('policy', $report['error']);
                if ($mode === 'rule-audit' || $mode === 'mixed-audit') {
                    self::assertStringContainsString('fixture.audit:project', $report['error']);
                }
                return;
            }
            self::assertSame($exit === 4 ? 1 : 0, $report['policy']['unjudged']);
            if ($mode === 'filtered-audit') {
                self::assertSame(1, $report['policy']['skipped']);
                self::assertSame([], $report['violations']);
            }
            if ($mode === 'ordinary') {
                self::assertSame('fixture.owner', $report['violations'][0]['channel']);
                self::assertSame([], $report['policy']['obligations'][0]['breaches']);
            }
            if (\in_array($mode, ['matched', 'unknown'], true)) {
                self::assertSame('Oops', $report['policy']['obligations'][0]['breaches'][0]['message']);
                self::assertSame('Oops', $report['violations'][0]['message']);
            }
        } finally {
            chdir($before);
            unlink($directory . '/Demo.php');
            unlink($directory . '/qmx.yaml');
            rmdir($directory);
        }
    }

    #[Test]
    public function itCarriesPolicyFromConfigurationThroughRunAndAllReportFormats(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-strict-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $before = getcwd();
        self::assertNotFalse($before);
        try {
            chdir($directory);
            file_put_contents('Demo.php', '<?php class Demo {}');
            file_put_contents('qmx.yaml', "paths: [Demo.php]\n");
            $container = (new ContainerFactory())->configure();
            $container->register(StrictFixtureRule::class, StrictFixtureRule::class)->addTag('qmx.rule');
            $container->compile();
            $command = $container->get(CheckCommand::class);
            self::assertInstanceOf(CheckCommand::class, $command);
            $tester = new CommandTester($command);
            $options = ['--no-cache' => true, '--workers' => '0', '--no-progress' => true, '--fail-on' => 'none'];
            $capture = ['capture_stderr_separately' => true];
            $strict = ['--strict-policy' => true, ...$options];
            self::assertSame(0, $tester->execute(['--format' => 'json', ...$strict], $capture), $tester->getDisplay() . $tester->getErrorOutput());
            $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(1, $report['policy']['required']);
            self::assertSame(1, $report['policy']['evaluated']);
            self::assertContains('qmx.yaml', $report['policy']['sources']);
            self::assertSame(0, $tester->execute(['--format' => 'gitlab', ...$strict], $capture));
            self::assertStringNotContainsString('Strict policy incomplete', $tester->getErrorOutput());
            file_put_contents('Demo.php', '<?php');
            foreach (['text', 'summary', 'health', 'json'] as $format) {
                self::assertSame(4, $tester->execute(['--format' => $format, ...$strict], $capture), $format);
                self::assertStringContainsString('Missing fixture evidence', $tester->getDisplay());
                self::assertStringNotContainsString('Missing fixture evidence', $tester->getErrorOutput());
            }
            foreach (['gitlab', 'github', 'checkstyle', 'sarif', 'metrics', 'html', 'suppressed'] as $format) {
                self::assertSame(4, $tester->execute(['--format' => $format, ...$strict], $capture), $format);
                self::assertStringNotContainsString('Strict policy incomplete', $tester->getDisplay());
                self::assertStringContainsString('Strict policy incomplete: required: 1, evaluated: 0, skipped: 0, unjudged: 1', $tester->getErrorOutput());
                self::assertStringContainsString('fixture.policy:project', $tester->getErrorOutput());
                self::assertStringContainsString('Missing fixture evidence%0Asecond line%E2%80%A8end', $tester->getErrorOutput());
                self::assertStringNotContainsString("\nsecond line", $tester->getErrorOutput());
            }
            self::assertSame(4, $tester->execute(['--format' => 'gitlab', ...$strict], [
                ...$capture,
                'verbosity' => OutputInterface::VERBOSITY_QUIET,
            ]));
            self::assertSame([], json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
            self::assertStringContainsString('Missing fixture evidence', $tester->getErrorOutput());
            self::assertSame(0, $tester->execute(['--format' => 'gitlab', ...$options], $capture));
            self::assertStringNotContainsString('Missing fixture evidence', $tester->getErrorOutput());
            self::assertSame(0, $tester->execute($options, $capture));
            self::assertStringContainsString('unjudged: 1', $tester->getDisplay());
            file_put_contents('qmx.yaml', "paths: [Demo.php]\nonly_rules: [complexity.ccn]\n");
            self::assertSame(3, $tester->execute($strict, $capture));
            self::assertStringContainsString('fixture.policy:project', $tester->getErrorOutput());
            self::assertStringContainsString('complexity.ccn', $tester->getErrorOutput());
            self::assertSame(0, $tester->execute($options, $capture));
            self::assertStringContainsString('skipped: 1', $tester->getDisplay());
        } finally {
            chdir($before);
            unlink($directory . '/Demo.php');
            unlink($directory . '/qmx.yaml');
            rmdir($directory);
        }
    }
}

final class StrictFixtureRule extends AbstractRule
{
    public const ChannelShape SHAPE = ChannelShape::Occurrence;
    public const string NAME = 'fixture.policy';
    public const string DESCRIPTION = 'Test policy';
    public const string DOCS_PAGE = 'rules/complexity.md';
    public const int REMEDIATION_MINUTES = 1;

    public static function getOptionsClass(): string
    {
        return StrictFixtureOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)];
    }

    public function analyze(AnalysisContext $context): array
    {
        if ($context->expectsPolicy(self::NAME, 'fixture')) {
            foreach ($context->metrics->allClassDeclarations() as $class) {
                $context->recordPolicy(self::NAME, 'fixture');
                return [];
            }
            $context->recordPolicy(self::NAME, 'fixture', ["Missing fixture evidence\nsecond line\u{2028}end"]);
        }
        return [];
    }
}

final readonly class StrictFixtureOptions implements RuleOptionsInterface, PolicyOptionsInterface
{
    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self();
    }

    public function policyObligations(): array
    {
        return [new PolicyObligation(StrictFixtureRule::NAME, 'fixture', new FindingChannel(StrictFixtureRule::NAME), SymbolLevel::Project, 'Test')];
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([]);
    }
}

class EarlyFixtureRule extends AbstractRule
{
    public const ChannelShape SHAPE = ChannelShape::Occurrence;
    public const string NAME = 'fixture.early';
    public const string DESCRIPTION = 'Other producer';
    public const string DOCS_PAGE = 'rules/complexity.md';
    public const int REMEDIATION_MINUTES = 1;

    public function __construct(RuleOptionsInterface $options, protected readonly string $mode = '')
    {
        parent::__construct($options);
    }

    public static function getOptionsClass(): string
    {
        return OtherFixtureOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [static::NAME => ChannelDeclaration::occurrence(SymbolLevel::Project)];
    }

    public function analyze(AnalysisContext $context): array
    {
        if ($this->mode === 'direct' || $context->expectsPolicy(AuditFixtureRule::NAME, 'audit')) {
            $context->recordPolicy(AuditFixtureRule::NAME, 'audit');
        }
        return [];
    }
}

final class LateFixtureRule extends EarlyFixtureRule
{
    public const string NAME = 'fixture.zzz';
    public const string DESCRIPTION = 'Later producer';
    public const string DOCS_PAGE = 'rules/complexity.md';
    public const int REMEDIATION_MINUTES = 1;
}

final class AuditFixtureRule extends EarlyFixtureRule
{
    public const string NAME = 'fixture.owner';
    public const string DESCRIPTION = 'Audit producer';
    public const string DOCS_PAGE = 'rules/complexity.md';
    public const int REMEDIATION_MINUTES = 1;

    public static function getOptionsClass(): string
    {
        return AuditFixtureOptions::class;
    }

    public function analyze(AnalysisContext $context): array
    {
        $keys = match ($this->mode) {
            'rule-audit', 'filtered-audit' => ['first', 'second'],
            'mixed-audit', 'ordinary' => ['first'],
            default => [],
        };
        $channel = $this->mode === 'ordinary' ? self::NAME : 'fixture.audit';
        $project = SymbolPath::forProject();
        return array_map(static fn(string $key): Finding => new Finding(
            Location::none(),
            MetricSubject::aggregate($project),
            $project,
            self::NAME,
            $channel,
            $key,
            Severity::Error,
            occurrenceKey: OccurrenceKey::semantic('fixture', ['key' => $key]),
        ), $keys);
    }
}

readonly class OtherFixtureOptions implements RuleOptionsInterface
{
    final public function __construct() {}

    public static function fromResolved(ResolvedRuleOptionValues $config): static
    {
        return new static();
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([]);
    }
}

final readonly class AuditFixtureOptions extends OtherFixtureOptions implements PolicyOptionsInterface
{
    public function policyObligations(): array
    {
        return [new PolicyObligation(AuditFixtureRule::NAME, 'audit', new FindingChannel('fixture.audit'), SymbolLevel::Project, 'Audit')];
    }
}

final readonly class AuditFixtureValidator implements ConfigurationValidatorInterface
{
    public function __construct(private string $mode) {}

    public static function producerRuleName(): string
    {
        return AuditFixtureRule::NAME;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }

    public static function channelDeclarations(): array
    {
        return ['fixture.audit' => ChannelDeclaration::occurrence(SymbolLevel::Project)->describedAs('Fixture audit')];
    }

    public function validate(AnalysisContext $context): array
    {
        if (\in_array($this->mode, ['earlier', 'later', 'direct', 'filtered-audit'], true)) {
            return [];
        }
        if ($this->mode === 'rule-audit' || $this->mode === 'ordinary') {
            $context->recordPolicy(self::producerRuleName(), 'audit');
            return [];
        }
        $project = SymbolPath::forProject();
        $finding = new Finding(Location::none(), MetricSubject::aggregate($project), $project, self::producerRuleName(), 'fixture.audit', 'Oops', Severity::Error);
        $context->recordPolicy(self::producerRuleName(), 'audit', $this->mode === 'unknown' ? ['Gap'] : [], $this->mode === 'validator' ? [] : [$finding]);
        return match ($this->mode) {
            'ledger' => [],
            'different' => [clone $finding],
            'duplicate' => [$finding, $finding],
            default => [$finding],
        };
    }
}
