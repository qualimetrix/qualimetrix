<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;

/** Lets `qmx man --fail-on` ask about an option that `man` itself does not have. */
final class OptionWords
{
    /** The same command line with the unknown long options as arguments. An input that is no command line stays as it is. */
    public static function in(InputInterface $input, InputDefinition $definition): InputInterface
    {
        if (!$input instanceof ArgvInput) {
            return $input;
        }
        $own = [];
        $words = [];
        // An unknown option before the name of the command is a mistake, not a question to the manual.
        $isAfterCommand = !$definition->hasArgument('command');
        $tokens = $input->getRawTokens();
        while ($tokens !== []) {
            $token = array_shift($tokens);
            if ($token === '--') {
                $words = [...$words, ...$tokens];
                break;
            }
            if (preg_match('/^-./', $token) !== 1) {
                $words[] = $token;
                $isAfterCommand = true;
            } elseif ($isAfterCommand && self::isUnknown($token, $definition)) {
                $words[] = explode('=', $token, 2)[0];
            } else {
                $own[] = $token;
                if (self::takesNext($token, $definition)) {
                    $own = [...$own, ...array_splice($tokens, 0, 1)];
                }
            }
        }

        return new ArgvInput(['qmx', ...$own, '--', ...$words]);
    }

    private static function isUnknown(string $token, InputDefinition $definition): bool
    {
        $name = substr(explode('=', $token, 2)[0], 2);

        return str_starts_with($token, '--') && !$definition->hasOption($name) && !$definition->hasNegation($name);
    }

    private static function takesNext(string $token, InputDefinition $definition): bool
    {
        if (str_starts_with($token, '--')) {
            $name = substr($token, 2);

            return $definition->hasOption($name) && $definition->getOption($name)->isValueRequired();
        }

        // In a set such as `-nd` the first option with a value takes the rest of the set, or the next word after its end.
        foreach (str_split(substr($token, 1)) as $index => $letter) {
            if (!$definition->hasShortcut($letter)) {
                return false;
            }
            if ($definition->getOptionForShortcut($letter)->acceptValue()) {
                return $index === \strlen($token) - 2;
            }
        }

        return false;
    }
}
