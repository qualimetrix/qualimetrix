<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\DocumentationCensus;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Application\CommandLoading\ProductCommandLoader;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Input\InputDefinition;

/**
 * Agents copy the synopses of `website/docs/llms.txt` as written, so an argument
 * in the wrong place or a retired option there becomes a failing command.
 *
 * The "Commands:" block must write the positional arguments of each command as
 * its definition declares them: `<name>` when required, `[name]` when optional,
 * in order. Every `--option` on a `vendor/bin/qmx` line of any fenced block must
 * exist on that command.
 *
 * Option values, the trailing comments and options the file leaves out are not
 * judged.
 */
final class LlmsIndexSynopsisTest extends TestCase
{
    private const string LLMS_TXT_PATH = __DIR__ . '/../../website/docs/llms.txt';

    /** @var array<string, InputDefinition> */
    private static array $definitions = [];

    public static function setUpBeforeClass(): void
    {
        $loader = new ProductCommandLoader(static fn() => (new ContainerFactory())->create());
        foreach (array_keys(ProductCommandLoader::NAMES) as $name) {
            self::$definitions[$name] = $loader->get($name)->getDefinition();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$definitions = [];
    }

    #[Test]
    public function itWritesTheArgumentsOfEveryCommandAsDeclared(): void
    {
        self::assertSame(1, preg_match('/Commands:\s*```\n(.*?)```/s', self::llmsTxt(), $block), 'llms.txt has no fenced "Commands:" block.');

        $written = [];
        $declared = [];
        foreach (self::invocations($block[1]) as [$command, $rest]) {
            $withoutOptions = (string) preg_replace('/\[--[^\]]*\]|--\S+/', '', $rest);
            preg_match_all('/<[^>]+>|\[[^\]]+\]/', $withoutOptions, $arguments);
            $written[$command] = implode(' ', $arguments[0]);
            $declared[$command] = self::declaredArguments($command);
        }

        self::assertSame(array_keys(ProductCommandLoader::NAMES), array_values(array_intersect(array_keys(ProductCommandLoader::NAMES), array_keys($written))));
        self::assertSame($declared, $written, 'llms.txt writes arguments differently from the command definitions.');
    }

    #[Test]
    public function itWritesOnlyOptionsTheCommandHas(): void
    {
        preg_match_all('/^```\w*\n(.*?)^```/ms', self::llmsTxt(), $blocks);
        $judged = 0;
        $unknown = [];
        foreach (self::invocations(implode("\n", $blocks[1])) as [$command, $rest]) {
            preg_match_all('/(?<![\w-])--([a-z][a-z-]*)/', $rest, $options);
            foreach ($options[1] as $option) {
                ++$judged;
                if (!self::$definitions[$command]->hasOption($option)) {
                    $unknown[] = $command . ' --' . $option;
                }
            }
        }

        self::assertGreaterThan(0, $judged, 'llms.txt writes no option on a command line.');
        self::assertSame([], $unknown, 'llms.txt writes options these commands do not have.');
    }

    private static function declaredArguments(string $command): string
    {
        $arguments = [];
        foreach (self::$definitions[$command]->getArguments() as $argument) {
            $arguments[] = \sprintf($argument->isRequired() ? '<%s>' : '[%s]', $argument->getName());
        }

        return implode(' ', $arguments);
    }

    /** @return list<array{string, string}> the command and the rest of its line without the comment */
    private static function invocations(string $text): array
    {
        preg_match_all('/^vendor\/bin\/qmx (\S+)(.*)$/m', $text, $lines, \PREG_SET_ORDER);
        self::assertNotSame([], $lines, 'llms.txt has no "vendor/bin/qmx" line.');

        $invocations = [];
        foreach ($lines as [, $command, $rest]) {
            self::assertArrayHasKey($command, self::$definitions, \sprintf('llms.txt invokes "%s", which is not a command.', $command));
            $invocations[] = [$command, (string) preg_replace('/\s#.*$/', '', $rest)];
        }

        return $invocations;
    }

    private static function llmsTxt(): string
    {
        $content = file_get_contents(self::LLMS_TXT_PATH);
        self::assertNotFalse($content, 'Could not read website/docs/llms.txt.');

        return $content;
    }
}
