<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(CheckCommand::class)]
final class StrictPolicyTest extends TestCase
{
    #[Test]
    public function itCarriesPolicyFromConfigurationThroughRunAndBothReportFormats(): void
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
            file_put_contents('Demo.php', '<?php');
            self::assertSame(4, $tester->execute(['--format' => 'text', ...$strict], $capture));
            self::assertStringContainsString('Missing fixture evidence', $tester->getDisplay());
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
            $context->recordPolicy(self::NAME, 'fixture', ['Missing fixture evidence']);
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
