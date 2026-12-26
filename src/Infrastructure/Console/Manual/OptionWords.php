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
        $tokens = $input->getRawTokens();
        while ($tokens !== []) {
            $token = array_shift($tokens);
            if ($token === '--') {
                $words = [...$words, ...$tokens];
                break;
            }
            if (!str_starts_with($token, '-') || $token === '-') {
                $words[] = $token;
            } elseif (self::isUnknown($token, $definition)) {
                $words[] = explode('=', $token, 2)[0];
            } else {
                $own[] = $token;
                if ($tokens !== [] && self::takesNext($token, $definition)) {
                    $own[] = array_shift($tokens);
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
        $name = ltrim($token, '-');

        return match (true) {
            $definition->hasOption($name) => $definition->getOption($name)->isValueRequired(),
            $definition->hasShortcut($name) => $definition->getOptionForShortcut($name)->isValueRequired(),
            default => false,
        };
    }
}
