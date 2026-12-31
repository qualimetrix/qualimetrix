<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityRule;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\CheckCommandDefinition;
use Qualimetrix\Infrastructure\Rule\RuleRegistry;
use Symfony\Component\Console\Command\Command;

#[CoversClass(CheckCommandDefinition::class)]
final class CheckCommandDefinitionTest extends TestCase
{
    #[Test]
    public function itRequiresClassificationOfEveryOptionAndRefusesAnExplicitDefault(): void
    {
        $command = new Command('check');
        CheckCommandDefinition::addOptions(new RuleOptionDocumentForms(), $command, new RuleRegistry([]));
        $definition = $command->getDefinition();
        $input = new \Symfony\Component\Console\Input\ArrayInput(['--strict-policy' => true, '--include-generated' => false], $definition);
        self::assertSame('Cannot combine --strict-policy with --include-generated.', \Qualimetrix\Infrastructure\Console\RunSetup\Finding\StrictPolicy::conflict($input, $definition, []));
        $command->addOption('unclassified');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('unclassified');
        \Qualimetrix\Infrastructure\Console\RunSetup\Finding\StrictPolicy::conflict($input, $definition, []);
    }

    #[Test]
    public function itRegistersABooleanAliasAsValueNone(): void
    {
        $command = new Command('test');
        $registry = new RuleRegistry([
            CircularDependencyRule::class,
        ]);

        CheckCommandDefinition::addOptions(new RuleOptionDocumentForms(), $command, $registry);

        $definition = $command->getDefinition();

        // 'circular-deps' maps to boolean 'enabled' — should be VALUE_NONE (no value accepted)
        $option = $definition->getOption('circular-deps');
        self::assertFalse(
            $option->acceptValue(),
            'Boolean alias "circular-deps" should not accept a value (VALUE_NONE)',
        );
    }

    #[Test]
    public function itRegistersANumericAliasAsValueRequired(): void
    {
        $command = new Command('test');
        $registry = new RuleRegistry([
            ComplexityRule::class,
        ]);

        CheckCommandDefinition::addOptions(new RuleOptionDocumentForms(), $command, $registry);

        $definition = $command->getDefinition();

        // 'cyclomatic-warning' maps to numeric threshold — should be VALUE_REQUIRED
        $option = $definition->getOption('cyclomatic-warning');
        self::assertTrue(
            $option->isValueRequired(),
            'Numeric alias "cyclomatic-warning" should require a value',
        );
    }

    #[Test]
    public function itReturnsOnlyTheRuleSpecificOptionNames(): void
    {
        $command = new Command('test');
        $registry = new RuleRegistry([
            ComplexityRule::class,
        ]);

        $ruleOptionNames = CheckCommandDefinition::addOptions(new RuleOptionDocumentForms(), $command, $registry);

        self::assertNotEmpty($ruleOptionNames);
        self::assertContains('cyclomatic-warning', $ruleOptionNames);
        self::assertContains('cyclomatic-error', $ruleOptionNames);

        // Core options should NOT be in the returned list
        self::assertNotContains('format', $ruleOptionNames);
        self::assertNotContains('workers', $ruleOptionNames);
        self::assertNotContains('disable-rule', $ruleOptionNames);
    }

    #[Test]
    public function itRegistersTheAllOptionAsValueNone(): void
    {
        $command = new Command('test');
        $registry = new RuleRegistry([]);

        CheckCommandDefinition::addOptions(new RuleOptionDocumentForms(), $command, $registry);

        $definition = $command->getDefinition();

        self::assertTrue($definition->hasOption('all'));

        $option = $definition->getOption('all');
        self::assertFalse($option->acceptValue(), '--all should be VALUE_NONE (boolean flag)');
    }

    /**
     * An existing target is written in place, so a write that fails midway
     * leaves it partly written; help that promised an atomic write told a
     * reader the opposite of what happens.
     */
    #[Test]
    public function itDescribesTheOutputWriteAsInPlaceRatherThanAtomic(): void
    {
        $command = new Command('test');

        CheckCommandDefinition::addOptions(new RuleOptionDocumentForms(), $command, new RuleRegistry([]));

        $description = $command->getDefinition()->getOption('output')->getDescription();

        self::assertStringNotContainsStringIgnoringCase('atomic', $description);
        self::assertStringContainsString('in place', $description);
    }
}
