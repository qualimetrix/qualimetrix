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
 * Discover attributed commands on disk independently of the lazy loader.
 * Check the composed map by exact class name, then resolve that service in
 * the product container. A missing entry or a mismatched class would otherwise
 * surface only when a caller requests that command.
 */
#[Group('integration')]
final class CommandRegistrationTest extends TestCase
{
    private const string COMMAND_DIRECTORY = __DIR__ . '/../../src/Infrastructure/Console';

    /** @param class-string<Command> $class */
    #[Test]
    #[DataProvider('provideCommandClasses')]
    public function itLoadsEveryDeclaredCommandFromTheContainerUnderTheNameTheBinaryUses(
        string $class,
        string $name,
    ): void {
        self::assertSame($class, ProductCommandLoader::NAMES[$name] ?? null);

        $command = (new ContainerFactory())->create()->get($class);
        self::assertInstanceOf($class, $command);
        self::assertSame($name, $command->getName());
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
