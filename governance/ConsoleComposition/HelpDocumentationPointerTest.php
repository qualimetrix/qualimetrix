<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\ConsoleComposition;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Application\CommandLoading\ProductCommandLoader;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

/**
 * Every command this repository registers names its entry of the built-in
 * manual in its `Help:` section, so a reader
 * who lands on `--help` for any one command is never the exception that a
 * hand-maintained list would eventually drop.
 *
 * Discover attributed classes independently of ProductCommandLoader::NAMES,
 * just as {@see CommandRegistrationTest} does, then load each command by name.
 *
 * **The population is not "every command a running `qmx` process answers
 * to."** Symfony adds `help`, `list`, `completion` and `_complete` to a live
 * `Application`; none of them carries an `#[AsCommand]` attribute under
 * `src/Infrastructure/Console/`, so the filesystem sweep already
 * leaves all four out on its own — named here so that silence is read as a
 * deliberate scope, not an oversight. (`list`'s own `Help:` section does
 * carry the pointer, appended by {@see \Qualimetrix\Infrastructure\Console\Application\Application::appendPointerToListCommandHelp()};
 * that mechanism belongs to the application, not to a command this
 * repository declares, so it is out of this guard's population and untested
 * here.)
 *
 * **This guard is silent on everything a command prints after it runs** —
 * the `Manual:` tail some commands write at the end of their output is a
 * separate mechanism, covered by each command's own functional tests. Some
 * registered commands have no such tail by design (`check` hands its output
 * to a formatter, `snapshot:export` writes the requested artifact and nothing
 * else), and asserting over the tail here would need exactly the per-command
 * exception table this guard is built to avoid needing for `Help:`.
 *
 * The command comes through {@see ProductCommandLoader}, which appends the line.
 */
#[Group('integration')]
final class HelpDocumentationPointerTest extends TestCase
{
    private const string COMMAND_DIRECTORY = __DIR__ . '/../../src/Infrastructure/Console';

    /** @param class-string<Command> $class */
    #[Test]
    #[DataProvider('provideCommandClasses')]
    public function itCarriesTheDocumentationPointerInItsHelp(string $class, string $name): void
    {
        $command = self::loader()->get($name);
        self::assertInstanceOf($class, $command);

        self::assertStringEndsWith(
            'Manual: qmx man command ' . $name,
            $command->getHelp(),
            \sprintf('The "%s" command\'s Help: text does not name its entry in the manual.', $name),
        );
    }

    private static function loader(): ProductCommandLoader
    {
        static $loader = null;

        return $loader ??= new ProductCommandLoader(static fn() => (new ContainerFactory())->create());
    }

    /**
     * A partial filesystem sweep could leave every remaining help case green.
     * Compare its size with the full map, including the graph command group.
     */
    #[Test]
    public function itRefusesWhenTheCommandSweepDisagreesWithTheBinaryMapCount(): void
    {
        $sweptCount = \count(iterator_to_array(self::provideCommandClasses()));
        $mappedCount = \count(ProductCommandLoader::NAMES);

        self::assertGreaterThan(0, $mappedCount, 'ProductCommandLoader::NAMES is empty.');
        self::assertSame(
            $mappedCount,
            $sweptCount,
            \sprintf(
                'The #[AsCommand] filesystem sweep found %d command(s) but ProductCommandLoader::NAMES has %d '
                . 'entries. One of the two sources is broken, and the Help: check above cannot be trusted until '
                . 'they agree.',
                $sweptCount,
                $mappedCount,
            ),
        );
    }

    /** @return iterable<string, array{class-string<Command>, string}> */
    public static function provideCommandClasses(): iterable
    {
        $directory = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::COMMAND_DIRECTORY, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($directory as $file) {
            \assert($file instanceof SplFileInfo);
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = self::classOf($file);
            if ($class === null || !is_subclass_of($class, Command::class)) {
                continue;
            }

            $attributes = (new ReflectionClass($class))->getAttributes(AsCommand::class);
            if ($attributes === []) {
                continue;
            }

            $name = $attributes[0]->newInstance()->name;
            yield $name => [$class, $name];
        }
    }

    /** @return ?class-string */
    private static function classOf(SplFileInfo $file): ?string
    {
        $source = (string) file_get_contents($file->getPathname());

        if (preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1) {
            return null;
        }

        $class = $namespace[1] . '\\' . $file->getBasename('.php');

        return class_exists($class) ? $class : null;
    }
}
